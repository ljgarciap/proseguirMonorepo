<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Amortizacion;
use App\Models\Cliente;
use App\Models\CreditoOrdinario;
use App\Models\DocumentPreset;
use App\Models\DocumentRequest;
use App\Models\DocumentRequestItem;
use App\Models\DocumentRequirement;
use App\Models\DocumentType;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SolicitudCredito;
use App\Models\TipoCredito;
use App\Models\TipoPersona;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * 2026-12-02 — borrar un requisito/plantilla en Config Requisitos no debe
 * borrar los documentos de los créditos ligados (en prod se perdieron 72
 * documentos de 7 créditos por el ON DELETE CASCADE de
 * document_request_items.document_requirement_id), recuperación de los ya
 * perdidos, y "Mis Cargas" oculta al cliente.
 */
class DocumentosCreditoProteccionTest extends TestCase
{
    use RefreshDatabase;

    private DocumentType $docCC;
    private User $admin;
    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->docCC = DocumentType::create(['nombre' => 'Cédula', 'codigo' => 'CC']);
        $this->admin = $this->makeUser('superadmin');
        $this->cliente = $this->makeUser('cliente');
    }

    private function makeUser(string $role): User
    {
        return User::create([
            'name' => ucfirst($role) . ' Prot',
            'email' => "{$role}.prot@test.com",
            'password' => bcrypt('password'),
            'numero_documento' => 'prot_' . uniqid(),
            'tipo_documento_id' => $this->docCC->id,
            'roles' => [$role],
        ]);
    }

    /**
     * Crédito con Etapa 1 dirigida por preset: 1 ítem con archivo cargado
     * en credito.documentos bajo 'req_item_{id}'.
     *
     * @return array{0: CreditoOrdinario, 1: DocumentRequestItem, 2: DocumentRequirement, 3: DocumentPreset, 4: DocumentRequest}
     */
    private function creditoConDocumento(string $estado = 'revision_documental'): array
    {
        $preset = DocumentPreset::create(['nombre' => 'Persona Jurídica', 'descripcion' => 'x']);
        $requirement = DocumentRequirement::create(['nombre' => 'RUT', 'activo' => true]);
        $preset->requirements()->attach([$requirement->id]);

        $tipoPersona = TipoPersona::firstOrCreate(['codigo' => 'NATURAL'], ['nombre' => 'Persona Natural']);
        $clienteRegistro = Cliente::create([
            'tipo_persona_id' => $tipoPersona->id,
            'tipo_documento_id' => $this->docCC->id,
            'numero_documento' => '900' . rand(1000, 9999),
            'identificacion' => '900' . rand(1000, 9999),
            'nombre' => 'Cliente Prot',
            'nombres' => 'Cliente',
            'primer_apellido' => 'Prot',
            'correo_electronico' => 'cliente.prot@test.com',
            'telefono' => '3000000000',
            'direccion' => 'Calle 1',
            'pais' => 'Colombia', 'departamento' => 'Valle', 'ciudad' => 'Cali', 'activo' => true,
        ]);

        $solicitud = SolicitudCredito::create([
            'cliente_id' => $clienteRegistro->id,
            'usuario_registra_id' => $this->admin->id,
            'tipo_credito_id' => TipoCredito::firstOrCreate(['codigo' => 'ORDINARIO'], ['nombre' => 'Crédito Ordinario'])->id,
            'monto_solicitado' => 10000000,
            'plazo_meses' => 12,
            'amortizacion_id' => Amortizacion::firstOrCreate(['codigo' => 'MENSUAL'], ['nombre' => 'Mensual'])->id,
            'destino_recurso' => 'Capital',
            'fuente_pago' => 'Ventas',
            'correo_notificacion' => 'cliente.prot@test.com',
            'asunto_notificacion' => 'Asunto',
            'mensaje_notificacion' => 'Mensaje',
        ]);

        $docRequest = DocumentRequest::create([
            'cliente_id' => $this->cliente->id,
            'creado_por' => $this->admin->id,
            'estado' => 'pendiente',
            'etapa' => 'inicial',
            'preset_id' => $preset->id,
            'preset_nombre' => $preset->nombre,
            'solicitud_credito_id' => $solicitud->id,
        ]);

        $item = DocumentRequestItem::create([
            'document_request_id' => $docRequest->id,
            'document_requirement_id' => $requirement->id,
            'estado' => 'aprobado',
        ]);

        $credito = CreditoOrdinario::iniciar(
            clienteId: $this->cliente->id,
            monto: 10000000,
            plazoMeses: 12,
            usuario: $this->admin->name,
            rol: 'coordinador_comercial',
            comentario: 'Solicitud registrada.',
            solicitudCreditoId: $solicitud->id,
            estadoInicial: $estado,
        );

        $ruta = "credito_documentos/{$credito->id}/1. RUT EMPRESA.pdf";
        Storage::disk('public')->put($ruta, 'pdf');
        $credito->documentos = array_merge($credito->documentos_raw ?? [], ['req_item_' . $item->id => [$ruta]]);
        $credito->save();

        return [$credito->fresh(), $item, $requirement, $preset, $docRequest];
    }

    // --- Protección al borrar requisitos ---

    public function test_borrar_requisito_en_uso_lo_desactiva_y_conserva_documentos_del_credito(): void
    {
        [$credito, $item, $requirement, $preset] = $this->creditoConDocumento();

        Passport::actingAs($this->admin);
        $this->deleteJson("/api/document-requirements/{$requirement->id}")
            ->assertOk()
            ->assertJson(['desactivado' => true, 'documentos_en_uso' => 1]);

        $this->assertDatabaseHas('document_requirements', ['id' => $requirement->id, 'activo' => false]);
        $this->assertDatabaseHas('document_request_items', ['id' => $item->id, 'estado' => 'aprobado']);
        $this->assertSame(0, $preset->requirements()->count(), 'el requisito desactivado sale de las plantillas');
        $this->assertArrayHasKey('req_item_' . $item->id, $credito->fresh()->documentos_raw);
        $this->assertTrue(ActivityLog::where('accion', 'requisito_documento_desactivado')->exists());
    }

    public function test_borrar_requisito_sin_uso_lo_elimina_y_deja_traza(): void
    {
        $requirement = DocumentRequirement::create(['nombre' => 'Nunca usado', 'activo' => true]);

        Passport::actingAs($this->admin);
        $this->deleteJson("/api/document-requirements/{$requirement->id}")
            ->assertOk()
            ->assertJson(['desactivado' => false]);

        $this->assertDatabaseMissing('document_requirements', ['id' => $requirement->id]);
        $this->assertTrue(ActivityLog::where('accion', 'requisito_documento_eliminado')->exists());
    }

    public function test_la_bd_impide_borrar_un_requisito_en_uso_por_cualquier_otro_camino(): void
    {
        [, , $requirement] = $this->creditoConDocumento();

        $this->expectException(QueryException::class);
        $requirement->delete();
    }

    // --- Protección al borrar plantillas ---

    public function test_borrar_plantilla_no_toca_los_documentos_del_credito(): void
    {
        [$credito, $item, , $preset, $docRequest] = $this->creditoConDocumento();

        Passport::actingAs($this->admin);
        $this->deleteJson("/api/document-presets/{$preset->id}")->assertOk();

        $this->assertDatabaseMissing('document_presets', ['id' => $preset->id]);
        $this->assertDatabaseHas('document_request_items', ['id' => $item->id]);
        $this->assertDatabaseHas('document_requests', ['id' => $docRequest->id, 'preset_id' => null, 'preset_nombre' => 'Persona Jurídica']);
        $this->assertArrayHasKey('req_item_' . $item->id, $credito->fresh()->documentos_raw);
        $this->assertTrue(ActivityLog::where('accion', 'plantilla_documentos_eliminada')->exists());
    }

    // --- Recuperación de documentos ya perdidos ---

    /** Simula el daño viejo: el ítem desapareció pero la clave quedó en el JSON. */
    private function perderItem(DocumentRequestItem $item): void
    {
        DocumentRequestItem::whereKey($item->id)->delete();
    }

    public function test_reconstruir_en_dry_run_no_escribe_nada(): void
    {
        [$credito, $item] = $this->creditoConDocumento();
        $this->perderItem($item);

        $this->artisan('creditos:reconstruir-documentos-huerfanos')->assertSuccessful();

        $this->assertSame(0, DocumentRequestItem::count());
        $this->assertArrayHasKey('req_item_' . $item->id, $credito->fresh()->documentos_raw);
    }

    public function test_reconstruir_credito_en_etapa1_queda_subido_y_renombra_la_clave(): void
    {
        [$credito, $item, , , $docRequest] = $this->creditoConDocumento('revision_documental');
        $this->perderItem($item);

        $this->artisan('creditos:reconstruir-documentos-huerfanos', ['--apply' => true])->assertSuccessful();

        $nuevo = DocumentRequestItem::sole();
        $this->assertSame($docRequest->id, $nuevo->document_request_id);
        $this->assertNull($nuevo->document_requirement_id);
        $this->assertSame('1. RUT EMPRESA', $nuevo->nombre_personalizado);
        $this->assertSame('subido', $nuevo->estado);

        $documentos = $credito->fresh()->documentos_raw;
        $this->assertArrayNotHasKey('req_item_' . $item->id, $documentos);
        $this->assertSame(["credito_documentos/{$credito->id}/1. RUT EMPRESA.pdf"], $documentos['req_item_' . $nuevo->id]);
        $this->assertTrue(ActivityLog::where('accion', 'documentos_credito_reconstruidos')->exists());

        // Idempotente: una segunda corrida no crea nada más.
        $this->artisan('creditos:reconstruir-documentos-huerfanos', ['--apply' => true])->assertSuccessful();
        $this->assertSame(1, DocumentRequestItem::count());
    }

    public function test_reconstruir_credito_que_ya_paso_etapa1_queda_aprobado(): void
    {
        [, $item] = $this->creditoConDocumento('comite_evaluacion');
        $this->perderItem($item);

        $this->artisan('creditos:reconstruir-documentos-huerfanos', ['--apply' => true])->assertSuccessful();

        $this->assertSame('aprobado', DocumentRequestItem::sole()->estado);
    }

    public function test_reconstruir_credito_negado_desde_etapa1_queda_subido(): void
    {
        [$credito, $item] = $this->creditoConDocumento('revision_documental');
        $historial = $credito->historial_estados;
        $historial[] = ['fecha' => now()->toIso8601String(), 'usuario' => 'x', 'rol' => 'coordinador_comercial',
            'estado_anterior' => 'revision_documental', 'estado_nuevo' => 'rechazado', 'comentario' => 'Negado'];
        $credito->update(['estado' => 'rechazado', 'historial_estados' => $historial]);
        $this->perderItem($item);

        $this->artisan('creditos:reconstruir-documentos-huerfanos', ['--apply' => true])->assertSuccessful();

        $this->assertSame('subido', DocumentRequestItem::sole()->estado);
    }

    // --- Vincular cargas de Mis Cargas a la Etapa 1 de un crédito ---

    /** Crédito sin lista de Etapa 1 (caso prod #15) + 2 cargas del cliente en Mis Cargas. */
    private function creditoSinListaConCargas(): array
    {
        Storage::fake('local');
        [$credito, , , , $docRequest] = $this->creditoConDocumento('revision_documental');
        $docRequest->items()->delete();
        $docRequest->delete();
        $credito->documentos = [];
        $credito->save();
        Storage::disk('public')->deleteDirectory("credito_documentos/{$credito->id}");

        $uploads = collect(['Renta 2025.pdf', 'Camara comercio.pdf'])->map(function ($nombre, $i) {
            Storage::put("client_uploads/hash{$i}.pdf", "contenido {$i}");
            return \App\Models\ClientUpload::create([
                'user_id' => $this->cliente->id, 'upload_role' => 'cliente',
                'filename' => "client_uploads/hash{$i}.pdf", 'original_name' => $nombre,
                'status' => 'pendiente', 'ocr_status' => 'exitoso',
            ]);
        });

        return [$credito->fresh(), $uploads];
    }

    public function test_vincular_cargas_en_dry_run_no_escribe_nada(): void
    {
        [$credito, $uploads] = $this->creditoSinListaConCargas();

        $this->artisan('creditos:vincular-cargas-cliente', ['credito' => $credito->id, '--upload' => $uploads->pluck('id')->all()])
            ->assertSuccessful();

        $this->assertSame(0, DocumentRequest::count());
        $this->assertSame(0, DocumentRequestItem::count());
        $this->assertSame([], Storage::disk('public')->allFiles("credito_documentos/{$credito->id}"));
    }

    public function test_vincular_cargas_crea_la_lista_de_etapa1_y_deja_los_documentos_visibles_en_el_credito(): void
    {
        [$credito, $uploads] = $this->creditoSinListaConCargas();

        $this->artisan('creditos:vincular-cargas-cliente', ['credito' => $credito->id, '--upload' => $uploads->pluck('id')->all(), '--apply' => true])
            ->assertSuccessful();

        $credito->refresh()->load('solicitudCredito.documentRequest');
        $lista = $credito->solicitudCredito->documentRequest;
        $this->assertNotNull($lista);
        $this->assertSame('inicial', $lista->etapa);

        $items = DocumentRequestItem::orderBy('id')->get();
        $this->assertSame(['Renta 2025', 'Camara comercio'], $items->pluck('nombre_personalizado')->all());
        $this->assertSame($uploads->pluck('id')->all(), $items->pluck('client_upload_id')->all());
        $this->assertSame(['subido', 'subido'], $items->pluck('estado')->all());
        $this->assertNull($items->first()->descripcion_personalizada);

        $docs = $credito->documentos_raw;
        $ruta = "credito_documentos/{$credito->id}/Renta 2025.pdf";
        $this->assertSame([$ruta], $docs['req_item_' . $items->first()->id]);
        $this->assertSame('contenido 0', Storage::disk('public')->get($ruta));
        // La carga original en Mis Cargas no se toca.
        $this->assertTrue(Storage::exists('client_uploads/hash0.pdf'));
        $this->assertSame('client_uploads/hash0.pdf', $uploads->first()->fresh()->filename);
        $this->assertSame(1, ActivityLog::where('accion', 'cargas_cliente_vinculadas_a_credito')->count());
    }

    public function test_vincular_cargas_es_idempotente_y_omite_cargas_ajenas_o_sin_archivo(): void
    {
        [$credito, $uploads] = $this->creditoSinListaConCargas();
        $ajena = \App\Models\ClientUpload::create([
            'user_id' => $this->admin->id, 'upload_role' => 'cliente', 'filename' => 'client_uploads/otro.pdf',
            'original_name' => 'otro.pdf', 'status' => 'pendiente', 'ocr_status' => 'exitoso',
        ]);
        Storage::put('client_uploads/otro.pdf', 'x');
        $sinArchivo = \App\Models\ClientUpload::create([
            'user_id' => $this->cliente->id, 'upload_role' => 'cliente', 'filename' => 'client_uploads/no-existe.pdf',
            'original_name' => 'perdido.pdf', 'status' => 'pendiente', 'ocr_status' => 'exitoso',
        ]);
        $ids = [...$uploads->pluck('id')->all(), $ajena->id, $sinArchivo->id];

        $this->artisan('creditos:vincular-cargas-cliente', ['credito' => $credito->id, '--upload' => $ids, '--apply' => true])->assertSuccessful();
        $this->artisan('creditos:vincular-cargas-cliente', ['credito' => $credito->id, '--upload' => $ids, '--apply' => true])->assertSuccessful();

        $this->assertSame(2, DocumentRequestItem::count());
        $this->assertSame(1, DocumentRequest::count());
        $this->assertCount(2, $credito->fresh()->documentos_raw);
        $this->assertCount(2, Storage::disk('public')->allFiles("credito_documentos/{$credito->id}"));
    }

    public function test_vincular_cargas_no_pisa_un_archivo_con_el_mismo_nombre(): void
    {
        [$credito, $uploads] = $this->creditoSinListaConCargas();
        Storage::disk('public')->put("credito_documentos/{$credito->id}/Renta 2025.pdf", 'previo');

        $this->artisan('creditos:vincular-cargas-cliente', ['credito' => $credito->id, '--upload' => [$uploads->first()->id], '--apply' => true])
            ->assertSuccessful();

        $this->assertSame('previo', Storage::disk('public')->get("credito_documentos/{$credito->id}/Renta 2025.pdf"));
        $this->assertSame('contenido 0', Storage::disk('public')->get("credito_documentos/{$credito->id}/Renta 2025 (2).pdf"));
    }

    // --- Mis Cargas oculta al cliente ---

    public function test_cliente_no_tiene_permiso_mis_cargas_y_la_migracion_lo_revoca(): void
    {
        $rol = Role::where('slug', 'cliente')->firstOrFail();
        $permiso = Permission::where('clave', 'client-upload')->firstOrFail();

        // Instalación nueva: el seeder ya no se lo asigna.
        $this->assertFalse($rol->permissions()->whereKey($permiso->id)->exists());

        // Ambiente existente (test/prod) con el grant viejo: la migración lo revoca.
        $rol->permissions()->syncWithoutDetaching([$permiso->id]);
        (require database_path('migrations/2026_12_02_100000_revocar_client_upload_a_cliente.php'))->up();
        $this->assertFalse($rol->permissions()->whereKey($permiso->id)->exists());

        // Mis Créditos sigue disponible.
        $this->assertTrue($rol->permissions()->where('clave', 'menu:creditos-cliente')->exists());
    }
}
