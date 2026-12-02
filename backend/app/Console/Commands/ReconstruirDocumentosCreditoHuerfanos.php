<?php

namespace App\Console\Commands;

use App\Models\ClientUpload;
use App\Models\CreditoOrdinario;
use App\Models\DocumentRequestItem;
use App\Services\ActivityLog\ActivityLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Recupera los documentos de Etapa 1 que los créditos perdieron cuando se
 * borraba un requisito del catálogo (FK en cascada sobre
 * document_request_items, corregida el 2026-12-02). El archivo nunca se
 * borró: la ruta sigue en credito_ordinarios.documentos bajo la clave
 * 'req_item_{id}' del ítem desaparecido. Este comando recrea un
 * DocumentRequestItem "ad-hoc" (sin requisito de catálogo, mismo mecanismo
 * que SCRUM-339) por cada clave huérfana y renombra la clave al id nuevo.
 *
 * Estado según la etapa del crédito (decisión de Luis 2026-12-02):
 * - Crédito aún en Etapa 1, o negado DESDE Etapa 1 → 'subido' (el Director
 *   de Crédito lo vuelve a revisar).
 * - Crédito que ya pasó Etapa 1 → 'aprobado' (ya fue revisado para avanzar).
 *
 * Por defecto es dry-run; solo escribe con --apply. Idempotente: una
 * segunda corrida no encuentra claves huérfanas.
 */
class ReconstruirDocumentosCreditoHuerfanos extends Command
{
    protected $signature = 'creditos:reconstruir-documentos-huerfanos
        {--apply : Escribe en la BD (sin esto solo muestra el plan)}
        {--credito=* : Limitar a uno o más IDs de crédito}';

    protected $description = 'Recrea los documentos de Etapa 1 que los créditos perdieron por el borrado en cascada de requisitos del catálogo, a partir de las rutas que siguen guardadas en credito_ordinarios.documentos.';

    public const ESTADOS_ETAPA_1 = [
        'revision_documental',
        'completar_solicitud',
        'validacion_documental_constructor',
        'completar_solicitud_constructor',
    ];

    public const DESCRIPCION_RECONSTRUIDO = 'Documento recuperado el 2026-12-02: el requisito original se eliminó del catálogo y el registro se había perdido. El nombre se tomó del archivo cargado.';

    public function handle(ActivityLogService $activityLog): int
    {
        $apply = (bool) $this->option('apply');
        $this->{$apply ? 'warn' : 'info'}($apply ? 'Modo APPLY: se va a escribir en la base de datos.' : 'Modo dry-run: no se escribe nada (usar --apply).');

        $query = CreditoOrdinario::with('solicitudCredito.documentRequest')->whereNotNull('documentos');
        if ($ids = $this->option('credito')) {
            $query->whereIn('id', $ids);
        }

        $filas = [];
        $totales = ['recuperados' => 0, 'sin_archivo' => 0, 'sin_solicitud' => 0, 'archivo_no_existe' => 0];

        foreach ($query->get() as $credito) {
            $documentos = $credito->documentos_raw ?? [];
            $huerfanas = $this->clavesHuerfanas($documentos);
            if (empty($huerfanas)) {
                continue;
            }

            $docRequest = $credito->solicitudCredito?->documentRequest;
            if (!$docRequest) {
                foreach ($huerfanas as $clave) {
                    $filas[] = [$credito->id, $clave, '—', '—', 'OMITIDO: el crédito no tiene solicitud de documentos de Etapa 1'];
                    $totales['sin_solicitud']++;
                }
                continue;
            }

            $estadoItem = self::estadoSegunEtapa($credito);
            $renombres = [];

            foreach ($huerfanas as $clave) {
                $rutas = $this->rutas($documentos[$clave]);
                if (empty($rutas)) {
                    $filas[] = [$credito->id, $clave, '—', '—', 'OMITIDO: la clave no tiene archivo'];
                    $totales['sin_archivo']++;
                    continue;
                }

                $nombre = pathinfo($rutas[0], PATHINFO_FILENAME);
                $existe = Storage::disk('public')->exists($rutas[0]);
                if (!$existe) {
                    $totales['archivo_no_existe']++;
                }

                $filas[] = [$credito->id, $clave, $nombre, $estadoItem, $existe ? 'OK' : 'OK (archivo NO está en disco)'];
                $renombres[$clave] = ['rutas' => $rutas, 'nombre' => $nombre];
                $totales['recuperados']++;
            }

            if ($apply && !empty($renombres)) {
                DB::transaction(function () use ($credito, $docRequest, $renombres, $estadoItem, $activityLog) {
                    // Releer dentro de la transacción con lock para no pisar
                    // una carga concurrente sobre el mismo crédito.
                    $credito = CreditoOrdinario::lockForUpdate()->find($credito->id);
                    $documentos = $credito->documentos_raw ?? [];
                    $nuevos = [];

                    foreach ($documentos as $clave => $valor) {
                        if (!isset($renombres[$clave]) || DocumentRequestItem::whereKey((int) substr($clave, 9))->exists()) {
                            $nuevos[$clave] = $valor;
                            continue;
                        }

                        $item = DocumentRequestItem::create([
                            'document_request_id' => $docRequest->id,
                            'document_requirement_id' => null,
                            'nombre_personalizado' => mb_substr($renombres[$clave]['nombre'], 0, 255),
                            'descripcion_personalizada' => self::DESCRIPCION_RECONSTRUIDO,
                            'client_upload_id' => $this->clientUploadId($renombres[$clave]['rutas'][0]),
                            'estado' => $estadoItem,
                        ]);
                        $nuevos['req_item_' . $item->id] = $valor;
                    }

                    $credito->documentos = $nuevos;
                    $credito->save();

                    $activityLog->registrar(
                        'documentos_credito_reconstruidos',
                        'Se recuperaron ' . count($renombres) . " documento(s) de Etapa 1 del crédito #{$credito->id} perdidos por el borrado de requisitos del catálogo.",
                        null,
                        $credito,
                        ['claves_originales' => array_keys($renombres), 'estado_asignado' => $estadoItem],
                    );
                });
            }
        }

        if (empty($filas)) {
            $this->info('No hay documentos huérfanos. Nada que recuperar.');
            return self::SUCCESS;
        }

        $this->table(['Crédito', 'Clave huérfana', 'Nombre recuperado', 'Estado', 'Resultado'], $filas);
        $this->line(sprintf(
            'Recuperables: %d | Sin archivo: %d | Sin solicitud: %d | Archivo ausente en disco: %d',
            $totales['recuperados'], $totales['sin_archivo'], $totales['sin_solicitud'], $totales['archivo_no_existe'],
        ));
        $this->{$apply ? 'info' : 'warn'}($apply ? 'Cambios aplicados.' : 'Dry-run: no se escribió nada.');

        return self::SUCCESS;
    }

    /** @return string[] */
    private function clavesHuerfanas(array $documentos): array
    {
        $ids = [];
        foreach (array_keys($documentos) as $clave) {
            if (preg_match('/^req_item_(\d+)$/', (string) $clave, $m)) {
                $ids[$clave] = (int) $m[1];
            }
        }
        if (empty($ids)) {
            return [];
        }

        $existentes = DocumentRequestItem::whereIn('id', array_values($ids))->pluck('id')->all();

        return array_keys(array_filter($ids, fn ($id) => !in_array($id, $existentes, true)));
    }

    /** @return string[] */
    private function rutas($valor): array
    {
        $lista = is_array($valor) ? $valor : ($valor ? [$valor] : []);

        return array_values(array_map(function ($ruta) {
            // Legacy: URL absoluta horneada con un APP_URL previo (SCRUM-148).
            $pos = strpos((string) $ruta, '/storage/');
            return $pos !== false && str_starts_with((string) $ruta, 'http') ? substr($ruta, $pos + 9) : (string) $ruta;
        }, array_filter($lista)));
    }

    public static function estadoSegunEtapa(CreditoOrdinario $credito): string
    {
        if (in_array($credito->estado, self::ESTADOS_ETAPA_1, true)) {
            return 'subido';
        }

        if ($credito->estado === 'rechazado') {
            $historial = $credito->historial_estados ?? [];
            $ultimo = end($historial) ?: [];
            if (in_array($ultimo['estado_anterior'] ?? null, self::ESTADOS_ETAPA_1, true)) {
                return 'subido';
            }
        }

        return 'aprobado';
    }

    private function clientUploadId(string $ruta): ?int
    {
        return ClientUpload::where('filename', $ruta)->latest('id')->value('id');
    }
}
