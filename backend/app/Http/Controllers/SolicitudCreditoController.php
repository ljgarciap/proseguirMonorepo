<?php

namespace App\Http\Controllers;

use App\Models\SolicitudCredito;
use App\Models\Visita;
use App\Models\Cliente;
use App\Models\User;
use App\Models\CreditoOrdinario;
use App\Models\DocumentPreset;
use App\Models\DocumentRequest;
use App\Models\DocumentRequestItem;
use App\Models\TipoPersona;
use App\Mail\SolicitudCreditoMail;
use App\Rules\MultipleEmails;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

class SolicitudCreditoController extends Controller
{
    /**
     * List pending credit requests from visits.
     */
    public function indexPending(Request $request)
    {
        // Get visits where requires credit is true and haven't been registered in solicitudes_credito yet
        $registeredVisits = SolicitudCredito::whereNotNull('visita_id')->pluck('visita_id')->toArray();

        $query = Visita::where('requiere_credito', true)
            ->whereNotIn('id', $registeredVisits)
            ->with(['cliente.tipoPersona', 'tipoCredito', 'amortizacion']);

        return response()->json($query->orderBy('fecha', 'desc')->get());
    }

    /**
     * List all registered credit requests (for history/audit).
     */
    public function index(Request $request)
    {
        // withExists('creditoOrdinario') agrega el flag boolean
        // credito_ordinario_exists (subquery liviana) para que el frontend
        // pueda deshabilitar tipo_credito_id en el formulario de edición sin
        // una llamada extra (SCRUM-159, hallazgo Senior Reviewer).
        $query = SolicitudCredito::with(['visita', 'cliente.tipoPersona', 'usuarioRegistra', 'tipoCredito', 'amortizacion', 'preset'])
            ->withExists('creditoOrdinario');

        return response()->json($query->orderBy('created_at', 'desc')->get());
    }

    /**
     * Store a newly created credit request.
     */
    public function store(Request $request)
    {
        $rules = [
            'visita_id' => 'nullable|exists:visitas,id',
            // SCRUM-185: 'nullable' — un cliente completamente nuevo no trae
            // cliente_id todavía (ver bloque de abajo, que valida en su lugar
            // los campos de identidad necesarios para crearlo).
            'cliente_id' => 'nullable|exists:clientes,id',
            'tipo_credito_id' => 'required|exists:tipo_creditos,id',
            'monto_solicitado' => 'required|numeric|min:0.01',
            'proyecto' => 'nullable|string',
            'plazo_meses' => 'required|integer|min:1',
            'amortizacion_id' => 'required|exists:amortizaciones,id',
            'amortizacion_otro' => [Rule::requiredIf(fn () => \App\Models\Amortizacion::esOtros($request->amortizacion_id)), 'nullable', 'string', 'max:255'],
            'destino_recurso' => 'required|string',
            'garantia' => 'nullable|string',
            'fuente_pago' => 'required|string',
            // SCRUM-347: acepta 1 o más destinatarios separados por coma
            // y/o punto y coma (ver MultipleEmails) — antes 'email' a secas
            // rechazaba de plano cualquier lista de más de un correo.
            'correo_notificacion' => ['required', 'string', new MultipleEmails()],
            'asunto_notificacion' => 'required|string',
            'mensaje_notificacion' => 'required|string',
            // 2026-12-02 (decisión de Luis): obligatorio y con al menos un
            // requisito. Sin plantilla no se crea la lista de Etapa 1 (bloque
            // 4 de abajo) y, con "Mis Cargas" oculta al cliente, el cliente
            // quedaba sin ningún lugar para cargar documentos (caso prod
            // CO-2026-QS8P13).
            'document_preset_id' => ['required', 'exists:document_presets,id', function ($attribute, $value, $fail) {
                if (!DocumentPreset::whereKey($value)->whereHas('requirements')->exists()) {
                    $fail('La plantilla documental seleccionada no tiene requisitos. Elija otra o configúrela en Config Requisitos.');
                }
            }],
        ];

        // SCRUM-185: 'cliente_id' viene vacío cuando se registra un cliente
        // completamente nuevo (campo "Asociar Cliente Existente" sin usar) —
        // el frontend permite enviar el formulario así (isFormValid() solo
        // exige numero_documento como alternativa). Antes esto hacía
        // Cliente::findOrFail(null), un ModelNotFoundException que Laravel
        // renderiza como 404 opaco, sin crear nada. Se arma la instancia en
        // memoria con los campos de identidad (el frontend siempre los
        // manda) para poder resolver tipoPersona/validar más abajo, igual
        // que con un cliente existente; el resto de campos del bloque de
        // guardado más abajo la completa y persiste.
        if ($request->filled('cliente_id')) {
            $cliente = Cliente::findOrFail($request->cliente_id);
        } else {
            $rules['tipo_persona_id'] = 'required|exists:tipo_personas,id';
            $rules['tipo_documento_id'] = 'required|exists:document_types,id';
            $rules['numero_documento'] = 'required|string|unique:clientes,numero_documento';
            $cliente = new Cliente([
                'tipo_persona_id' => $request->tipo_persona_id,
                'tipo_documento_id' => $request->tipo_documento_id,
                'numero_documento' => $request->numero_documento,
                'activo' => true,
            ]);
        }
        $tipoPersona = $cliente->tipoPersona;
        $codigoPersona = $tipoPersona ? strtoupper($tipoPersona->codigo) : 'NATURAL';

        // Información del Proyecto es obligatoria solo para Crédito Constructor
        // (SCRUM-120 Fase 2 / SCRUM-141) — la bandeja de Informe Técnico la necesita.
        $tipoCreditoSolicitud = \App\Models\TipoCredito::find($request->tipo_credito_id);
        $codigoTipoCreditoSolicitud = $tipoCreditoSolicitud ? strtoupper($tipoCreditoSolicitud->codigo) : null;
        if ($codigoTipoCreditoSolicitud === 'CONSTRUCTOR') {
            $rules['proyecto'] = 'required|string';
            $rules['proyecto_direccion'] = 'required|string';
            $rules['proyecto_departamento_id'] = 'required|exists:departamentos,id';
            $rules['proyecto_ciudad_id'] = [
                'required',
                Rule::exists('ciudades', 'id')->where(function ($query) use ($request) {
                    $query->where('departamento_id', $request->proyecto_departamento_id);
                }),
            ];
        }

        if ($codigoPersona === 'NATURAL') {
            $rules['nombres'] = 'required|string';
            $rules['primer_apellido'] = 'required|string';
            $rules['segundo_apellido'] = 'nullable|string';
            $rules['correo_electronico'] = 'required|email';
            $rules['telefono'] = 'required|string';
            $rules['direccion'] = 'required|string';
            $rules['pais'] = 'required|string';
            $rules['departamento_id'] = 'required|exists:departamentos,id';
            $rules['ciudad_id'] = [
                'required',
                Rule::exists('ciudades', 'id')->where(function ($query) use ($request) {
                    $query->where('departamento_id', $request->departamento_id);
                }),
            ];
        } else {
            // Juridica
            $rules['nombre_razon_social'] = 'required|string';
            $rules['tipo_empresa'] = 'required|string';
            $rules['actividad_economica'] = 'required|string';
            $rules['correo_electronico_empresarial'] = 'required|email';
            $rules['telefono'] = 'required|string';
            $rules['direccion'] = 'required|string';
            $rules['pais'] = 'required|string';
            $rules['departamento_id'] = 'required|exists:departamentos,id';
            $rules['ciudad_id'] = [
                'required',
                Rule::exists('ciudades', 'id')->where(function ($query) use ($request) {
                    $query->where('departamento_id', $request->departamento_id);
                }),
            ];

            // Representative Legal
            $rules['rep_tipo_documento_id'] = 'required|exists:document_types,id';
            $rules['rep_numero_documento'] = 'required|string';
            $rules['rep_nombres'] = 'required|string';
            $rules['rep_primer_apellido'] = 'required|string';
            $rules['rep_segundo_apellido'] = 'nullable|string';
            $rules['rep_cargo'] = 'required|string';
            $rules['rep_correo_electronico'] = 'required|email';
            $rules['rep_telefono'] = 'required|string';
        }

        $validated = $request->validate($rules);

        return DB::transaction(function () use ($request, $cliente, $codigoPersona, $validated) {
            // 1. Update Cliente information with the validated client details.
            // SCRUM-185: fill()->save() en vez de update() — update() no hace
            // nada (retorna false sin persistir) si $cliente todavía no existe
            // en BD, que es exactamente el caso de un cliente nuevo armado
            // arriba. fill()->save() hace INSERT o UPDATE según corresponda,
            // igual en ambos casos.
            if ($codigoPersona === 'NATURAL') {
                $cliente->fill([
                    'nombres' => $validated['nombres'],
                    'primer_apellido' => $validated['primer_apellido'],
                    'segundo_apellido' => $validated['segundo_apellido'] ?? null,
                    'correo_electronico' => $validated['correo_electronico'],
                    'telefono' => $validated['telefono'],
                    'direccion' => $validated['direccion'],
                    'pais' => $validated['pais'],
                    'departamento_id' => $validated['departamento_id'],
                    'ciudad_id' => $validated['ciudad_id'],
                ])->save();
            } else {
                $cliente->fill([
                    'nombre_razon_social' => $validated['nombre_razon_social'],
                    'tipo_empresa' => $validated['tipo_empresa'],
                    'actividad_economica' => $validated['actividad_economica'],
                    'correo_electronico_empresarial' => $validated['correo_electronico_empresarial'],
                    'telefono' => $validated['telefono'],
                    'direccion' => $validated['direccion'],
                    'pais' => $validated['pais'],
                    'departamento_id' => $validated['departamento_id'],
                    'ciudad_id' => $validated['ciudad_id'],
                    'rep_tipo_documento_id' => $validated['rep_tipo_documento_id'],
                    'rep_numero_documento' => $validated['rep_numero_documento'],
                    'rep_nombres' => $validated['rep_nombres'],
                    'rep_primer_apellido' => $validated['rep_primer_apellido'],
                    'rep_segundo_apellido' => $validated['rep_segundo_apellido'] ?? null,
                    'rep_cargo' => $validated['rep_cargo'],
                    'rep_correo_electronico' => $validated['rep_correo_electronico'],
                    'rep_telefono' => $validated['rep_telefono'],
                ])->save();
            }

            // 2. Ensure User exists and sync their details
            $cleanPassword = str_replace('-', '', $cliente->numero_documento);
            $email = ($codigoPersona === 'NATURAL') 
                ? $cliente->correo_electronico 
                : $cliente->correo_electronico_empresarial;

            $user = User::withTrashed()->where('numero_documento', $cliente->numero_documento)->first();

            $userData = [
                'name' => $cliente->nombre,
                'email' => $email,
                'tipo_documento_id' => $cliente->tipo_documento_id,
                'roles' => ['cliente'],
            ];

            if (!$user) {
                $userData['numero_documento'] = $cliente->numero_documento;
                $userData['password'] = Hash::make($cleanPassword);
                $user = User::create($userData);
            } else {
                $user->update($userData);
                if ($user->trashed()) {
                    $user->restore();
                }
            }

            // 3. Save SolicitudCredito
            $solicitud = SolicitudCredito::create([
                'visita_id' => $validated['visita_id'] ?? null,
                'cliente_id' => $cliente->id,
                'usuario_registra_id' => $request->user()->id,
                'tipo_credito_id' => $validated['tipo_credito_id'],
                'proyecto' => $validated['proyecto'] ?? null,
                'proyecto_direccion' => $validated['proyecto_direccion'] ?? null,
                'proyecto_departamento_id' => $validated['proyecto_departamento_id'] ?? null,
                'proyecto_ciudad_id' => $validated['proyecto_ciudad_id'] ?? null,
                'monto_solicitado' => $validated['monto_solicitado'],
                'plazo_meses' => $validated['plazo_meses'],
                'amortizacion_id' => $validated['amortizacion_id'],
                'amortizacion_otro' => \App\Models\Amortizacion::esOtros($validated['amortizacion_id']) ? trim($validated['amortizacion_otro'] ?? '') : null,
                'destino_recurso' => $validated['destino_recurso'],
                'garantia' => $validated['garantia'] ?? null,
                'fuente_pago' => $validated['fuente_pago'],
                'correo_notificacion' => $validated['correo_notificacion'],
                'asunto_notificacion' => $validated['asunto_notificacion'],
                'mensaje_notificacion' => $validated['mensaje_notificacion'],
                'document_preset_id' => $validated['document_preset_id'] ?? null,
            ]);

            // 3.1. Automatically start the BPMN CreditoOrdinario workflow for
            // ORDINARIO (comité completo) y CONSTRUCTOR (SCRUM-120: solo hasta
            // Informe Técnico en esta fase, sin pasar por comité/desembolso).
            $tipoCredito = \App\Models\TipoCredito::find($validated['tipo_credito_id']);
            $codigoTipoCredito = $tipoCredito ? strtoupper($tipoCredito->codigo) : null;

            if (in_array($codigoTipoCredito, ['ORDINARIO', 'CONSTRUCTOR'])) {
                $activeRole = $request->header('X-Active-Role')
                    ?? (($request->user()->roles && is_array($request->user()->roles))
                        ? ($request->user()->roles[0] ?? 'coordinador_comercial')
                        : 'coordinador_comercial');

                if ($codigoTipoCredito === 'CONSTRUCTOR') {
                    \App\Models\CreditoOrdinario::iniciar(
                        clienteId:  $user->id,
                        monto:      $validated['monto_solicitado'],
                        plazoMeses: $validated['plazo_meses'],
                        usuario:    $request->user()->name,
                        rol:        $activeRole,
                        comentario: 'Solicitud de crédito Constructor registrada. Esperando validación de documentación para habilitar el Informe Técnico.',
                        solicitudCreditoId: $solicitud->id,
                        estadoInicial: 'validacion_documental_constructor',
                        documentosIniciales: []
                    );
                } else {
                    \App\Models\CreditoOrdinario::iniciar(
                        clienteId:  $user->id,
                        monto:      $validated['monto_solicitado'],
                        plazoMeses: $validated['plazo_meses'],
                        usuario:    $request->user()->name,
                        rol:        $activeRole,
                        comentario: 'Solicitud de crédito ordinario registrada e iniciada desde el módulo de solicitudes.',
                        solicitudCreditoId: $solicitud->id
                    );
                }
            }

            // 4. Create DocumentRequest in the database if document_preset_id is provided
            // SCRUM-152: cada SolicitudCredito tiene su propio DocumentRequest 1:1
            // (SolicitudCredito::documentRequest() es hasOne por solicitud_credito_id).
            // Antes se reutilizaba cualquier DocumentRequest "pendiente" del mismo
            // cliente y se le mezclaban los requisitos del preset nuevo — si ese
            // request ya pertenecía a otra solicitud, esta solicitud quedaba sin
            // documentRequest propio y Etapa 1 caía al fallback genérico de 4
            // documentos fijos en vez de mostrar los del preset elegido.
            $documentosRequeridos = [];
            if ($validated['document_preset_id'] ?? null) {
                $preset = DocumentPreset::findOrFail($validated['document_preset_id']);
                $requirementIds = $preset->requirements()->pluck('document_requirements.id')->toArray();
                $documentosRequeridos = $preset->requirements()->pluck('nombre')->toArray();

                if (count($requirementIds) > 0) {
                    $docRequest = DocumentRequest::create([
                        'cliente_id' => $user->id,
                        'creado_por' => $request->user()->id,
                        'solicitud_credito_id' => $solicitud->id,
                        'estado' => 'pendiente',
                        // SCRUM-229: tagea el DocumentRequest original de Etapa 1
                        // para que SolicitudCredito::documentRequest() nunca lo
                        // confunda con el de garantías/pre-comité (mismo
                        // solicitud_credito_id, ver GestionCreditoController::
                        // crearSolicitudDocumentos()).
                        'etapa' => 'inicial',
                        'preset_id' => $validated['document_preset_id'],
                        'preset_nombre' => $preset->nombre,
                    ]);

                    foreach ($requirementIds as $reqId) {
                        DocumentRequestItem::create([
                            'document_request_id' => $docRequest->id,
                            'document_requirement_id' => $reqId,
                            'estado' => 'pendiente'
                        ]);
                    }
                }
            }

            // 5. Send Notification Email
            // SCRUM-328: AuthController::login() SOLO acepta numero_documento
            // (no hay login por email — ver frontend/.../auth/login, el
            // único campo es "Número de Documento"), así que el "Usuario:"
            // del correo debe ser $cliente->numero_documento, no $email. El
            // fix de SCRUM-244 (docblock de SolicitudCreditoMail) asumió que
            // el usuario de acceso era el correo — nunca lo fue.
            // $cleanPassword sigue siendo la clave real ya usada para
            // aprovisionar el User en el paso 2.
            //
            // SCRUM-335: Mail::send() es síncrono y estaba DENTRO de la misma
            // transacción que crea el Cliente/User/SolicitudCredito/CreditoOrdinario/
            // DocumentRequest — cualquier falla del proveedor de correo (Graph API,
            // DNS, red) tumbaba TODA la transacción con un 500 genérico, perdiendo
            // el registro completo pese a que el crédito en sí no tenía ningún
            // problema. Causa real del rebote: outage de salida a internet en el
            // servidor test (ver comentario en Jira), no un bug de esta lógica.
            // Mismo patrón try/catch + log ya usado en GestionCreditoController
            // para notificaciones que no deben bloquear la acción de negocio.
            $notificacionEnviada = true;
            try {
                // SCRUM-347: 'correo_notificacion' puede traer varios
                // destinatarios separados por coma/punto y coma — se
                // reparten en Mail::to() (acepta array), no como un único
                // string con todos adentro.
                Mail::to(MultipleEmails::parse($solicitud->correo_notificacion))->send(new SolicitudCreditoMail($solicitud, $documentosRequeridos, $cliente->numero_documento, $cleanPassword));
            } catch (Throwable $e) {
                $notificacionEnviada = false;
                Log::error('Falló el envío de la notificación de registro de solicitud de crédito.', [
                    'solicitud_id' => $solicitud->id,
                    'correo_notificacion' => $solicitud->correo_notificacion,
                    'error' => $e->getMessage(),
                ]);
            }

            return response()->json(
                $solicitud->load(['visita', 'cliente', 'usuarioRegistra', 'tipoCredito', 'amortizacion'])
                    ->setAttribute('notificacion_enviada', $notificacionEnviada),
                201
            );
        });
    }

    /**
     * SCRUM-159: permite al Coordinador Comercial (y superadmin) editar la
     * sección "Condiciones Financieras del Crédito" de una solicitud ya
     * registrada por el Gerente desde el registro de visita. Alcance
     * acotado a propósito a los 7 campos de esa sección — no toca cliente,
     * representante legal, información del proyecto ni notificación.
     *
     * Decisión de negocio de Luis: editable en cualquier estado abierto de
     * la solicitud (sin restricción por estado del workflow) y sin control
     * de concurrencia adicional.
     */
    public function update(Request $request, SolicitudCredito $solicitudCredito)
    {
        $validated = $request->validate([
            'tipo_credito_id' => 'required|exists:tipo_creditos,id',
            'monto_solicitado' => 'required|numeric|min:0.01',
            'plazo_meses' => 'required|integer|min:1',
            'amortizacion_id' => 'required|exists:amortizaciones,id',
            'amortizacion_otro' => [Rule::requiredIf(fn () => \App\Models\Amortizacion::esOtros($request->amortizacion_id)), 'nullable', 'string', 'max:255'],
            'destino_recurso' => 'required|string',
            'garantia' => 'nullable|string',
            'fuente_pago' => 'required|string',
        ]);
        if (!\App\Models\Amortizacion::esOtros($validated['amortizacion_id'])) {
            $validated['amortizacion_otro'] = null;
        }

        // SCRUM-159 (hallazgo Senior Reviewer): tipo_credito_id no se puede
        // cambiar si ya existe un CreditoOrdinario (workflow BPMN) asociado
        // a esta solicitud — InformeTecnicoController::index() filtra la
        // bandeja con un join EN VIVO contra el tipo de crédito actual, así
        // que cambiarlo con el flujo ya en curso desincroniza el expediente
        // de esa bandeja. El resto de los campos siguen editables siempre.
        if ((int) $validated['tipo_credito_id'] !== (int) $solicitudCredito->tipo_credito_id) {
            $tieneCreditoOrdinario = CreditoOrdinario::where('solicitud_credito_id', $solicitudCredito->id)->exists();

            if ($tieneCreditoOrdinario) {
                return response()->json([
                    'message' => 'No se puede cambiar el tipo de crédito: ya existe un flujo de Crédito Ordinario en curso para esta solicitud.',
                ], 422);
            }
        }

        $solicitudCredito->update($validated);

        return response()->json(
            $solicitudCredito->load(['visita', 'cliente', 'usuarioRegistra', 'tipoCredito', 'amortizacion'])
        );
    }
}
