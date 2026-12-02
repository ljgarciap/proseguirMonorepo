<?php

namespace App\Console\Commands;

use App\Models\ClientUpload;
use App\Models\CreditoOrdinario;
use App\Models\DocumentRequest;
use App\Models\DocumentRequestItem;
use App\Models\User;
use App\Services\ActivityLog\ActivityLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Liga archivos que el cliente subió por "Mis Cargas" (client_uploads, disco
 * por defecto) a la Etapa 1 de un crédito, como si los hubiera cargado desde
 * "Mis Créditos". Nace del crédito CO-2026-QS8P13 (prod id 15, 2026-12-02):
 * se registró sin plantilla documental, así que nunca tuvo lista de
 * documentos de Etapa 1 y el cliente subió sus 14 anexos por Mis Cargas —
 * pantalla que se le oculta al cliente desde esta misma fecha.
 *
 * Por cada carga:
 * - copia el archivo al disco 'public' en credito_documentos/{id}/ (mismo
 *   lugar que una carga normal de Etapa 1, así funciona el link directo);
 * - crea un DocumentRequestItem ad-hoc (sin requisito de catálogo, patrón
 *   SCRUM-339) ligado a la carga ORIGINAL (client_upload_id): no se duplica
 *   la carga y aprobar/rechazar el ítem actualiza esa misma carga;
 * - agrega la clave req_item_{id} al JSON documentos del crédito.
 * Si el crédito no tiene lista de Etapa 1, la crea (etapa 'inicial').
 *
 * El archivo original en client_uploads/ no se toca. Dry-run por defecto;
 * idempotente: una carga ya ligada a un ítem se omite.
 */
class VincularCargasClienteACredito extends Command
{
    protected $signature = 'creditos:vincular-cargas-cliente
        {credito : ID del crédito}
        {--upload=* : IDs de client_uploads a vincular (obligatorio, explícito)}
        {--apply : Escribe en la BD y copia archivos (sin esto solo muestra el plan)}';

    protected $description = 'Vincula cargas de "Mis Cargas" del cliente como documentos de Etapa 1 de un crédito.';

    public function handle(ActivityLogService $activityLog): int
    {
        $apply = (bool) $this->option('apply');
        $this->{$apply ? 'warn' : 'info'}($apply ? 'Modo APPLY: se va a escribir en la base de datos.' : 'Modo dry-run: no se escribe nada (usar --apply).');

        $credito = CreditoOrdinario::with('solicitudCredito.documentRequest')->find($this->argument('credito'));
        if (!$credito || !$credito->solicitudCredito) {
            $this->error('El crédito no existe o no tiene solicitud de crédito.');
            return self::FAILURE;
        }

        $ids = array_map('intval', (array) $this->option('upload'));
        if (empty($ids)) {
            $this->error('Indique las cargas a vincular con --upload=ID (una o más).');
            return self::FAILURE;
        }

        $estado = ReconstruirDocumentosCreditoHuerfanos::estadoSegunEtapa($credito);
        $uploads = ClientUpload::whereIn('id', $ids)->get()->keyBy('id');
        $filas = [];
        $aVincular = [];

        foreach ($ids as $id) {
            $upload = $uploads->get($id);
            $motivo = match (true) {
                !$upload => 'OMITIDA: la carga no existe',
                (int) $upload->user_id !== (int) $credito->cliente_id => 'OMITIDA: la carga es de otro usuario',
                DocumentRequestItem::where('client_upload_id', $id)->exists() => 'OMITIDA: ya está vinculada a un documento',
                !Storage::exists($upload->filename) => 'OMITIDA: el archivo no está en disco',
                default => null,
            };
            $filas[] = [$id, $upload?->original_name ?? '—', $motivo ? '—' : $estado, $motivo ?? 'OK'];
            if (!$motivo) {
                $aVincular[] = $upload;
            }
        }

        $this->line("Crédito #{$credito->id} ({$credito->numero_solicitud}) — estado '{$credito->estado}'. Lista de Etapa 1: "
            . ($credito->solicitudCredito->documentRequest ? '#' . $credito->solicitudCredito->documentRequest->id : 'NO EXISTE (se crea)'));
        $this->table(['Carga', 'Archivo', 'Estado del documento', 'Resultado'], $filas);

        if (!$apply || empty($aVincular)) {
            $this->{empty($aVincular) ? 'info' : 'warn'}(empty($aVincular) ? 'Nada que vincular.' : 'Dry-run: no se escribió nada.');
            return self::SUCCESS;
        }

        $copiados = [];
        try {
            DB::transaction(function () use ($credito, $aVincular, $estado, $activityLog, &$copiados) {
                $credito = CreditoOrdinario::with('solicitudCredito.documentRequest')->lockForUpdate()->find($credito->id);
                $docRequest = $credito->solicitudCredito->documentRequest ?? DocumentRequest::create([
                    'cliente_id' => $credito->cliente_id,
                    'creado_por' => $this->usuarioSistema(),
                    'solicitud_credito_id' => $credito->solicitud_credito_id,
                    'estado' => 'pendiente',
                    'etapa' => 'inicial',
                ]);

                $documentos = $credito->documentos_raw ?? [];
                $vinculados = [];

                foreach ($aVincular as $upload) {
                    $destino = $this->destinoLibre($credito->id, $upload->original_name ?: basename($upload->filename));
                    $stream = Storage::readStream($upload->filename);
                    $copiados[] = $destino;
                    try {
                        Storage::disk('public')->writeStream($destino, $stream);
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }

                    $item = DocumentRequestItem::create([
                        'document_request_id' => $docRequest->id,
                        'document_requirement_id' => null,
                        'nombre_personalizado' => mb_substr(pathinfo($upload->original_name ?: $upload->filename, PATHINFO_FILENAME), 0, 255),
                        'client_upload_id' => $upload->id,
                        'estado' => $estado,
                    ]);
                    $documentos['req_item_' . $item->id] = [$destino];
                    $vinculados[$upload->id] = $item->id;
                }

                $credito->documentos = $documentos;
                $credito->save();

                $activityLog->registrar(
                    'cargas_cliente_vinculadas_a_credito',
                    'Se vincularon ' . count($vinculados) . " carga(s) de Mis Cargas como documentos de Etapa 1 del crédito #{$credito->id}.",
                    null,
                    $credito,
                    ['upload_a_item' => $vinculados, 'document_request_id' => $docRequest->id, 'estado_asignado' => $estado],
                );
            });
        } catch (\Throwable $e) {
            // La BD hizo rollback: no dejar copias sueltas en el disco público.
            Storage::disk('public')->delete($copiados);
            throw $e;
        }

        $this->info('Cambios aplicados: ' . count($aVincular) . ' documento(s) vinculados.');
        return self::SUCCESS;
    }

    private function destinoLibre(int $creditoId, string $nombre): string
    {
        $base = pathinfo($nombre, PATHINFO_FILENAME);
        $ext = pathinfo($nombre, PATHINFO_EXTENSION);
        $ruta = "credito_documentos/{$creditoId}/{$nombre}";
        for ($n = 2; Storage::disk('public')->exists($ruta); $n++) {
            $ruta = "credito_documentos/{$creditoId}/{$base} ({$n})" . ($ext ? ".{$ext}" : '');
        }
        return $ruta;
    }

    private function usuarioSistema(): int
    {
        $id = User::where('roles', 'like', '%superadmin%')->orderBy('id')->value('id');
        if (!$id) {
            throw new \RuntimeException('No hay usuario superadmin para registrar como creador de la lista de documentos.');
        }
        return $id;
    }
}
