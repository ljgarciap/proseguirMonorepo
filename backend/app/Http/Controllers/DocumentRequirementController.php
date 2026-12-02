<?php

namespace App\Http\Controllers;

use App\Models\DocumentRequestItem;
use App\Models\DocumentRequirement;
use App\Services\ActivityLog\ActivityLogService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class DocumentRequirementController extends Controller
{
    public function __construct(private ActivityLogService $activityLog)
    {
    }

    public function index()
    {
        return response()->json(DocumentRequirement::orderBy('nombre')->get());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'nombre' => 'required|string|max:255',
            'descripcion' => 'nullable|string',
            'activo' => 'nullable|boolean',
            'tiene_plantilla' => 'nullable|boolean',
            'plantilla' => 'nullable|file|max:10240'
        ]);

        if (isset($data['tiene_plantilla'])) {
            $data['tiene_plantilla'] = filter_var($data['tiene_plantilla'], FILTER_VALIDATE_BOOLEAN);
        }

        if ($request->hasFile('plantilla')) {
            $file = $request->file('plantilla');
            $path = $file->store('document_templates', 'public');
            $data['plantilla_path'] = $path;
            $data['plantilla_nombre'] = $file->getClientOriginalName();
            $data['tiene_plantilla'] = true;
        }

        $requirement = DocumentRequirement::create($data);
        return response()->json($requirement, 201);
    }

    public function update(Request $request, $id)
    {
        $requirement = DocumentRequirement::findOrFail($id);

        // Standard PUT/PATCH with files in PHP sometimes requires POST with _method spoofing.
        // We handle fields safely here.
        $data = $request->validate([
            'nombre' => 'sometimes|required|string|max:255',
            'descripcion' => 'nullable|string',
            'activo' => 'nullable|boolean',
            'tiene_plantilla' => 'nullable|boolean',
            'plantilla' => 'nullable|file|max:10240'
        ]);

        if (isset($data['tiene_plantilla'])) {
            $data['tiene_plantilla'] = filter_var($data['tiene_plantilla'], FILTER_VALIDATE_BOOLEAN);
        }

        if ($request->hasFile('plantilla')) {
            if ($requirement->plantilla_path && Storage::disk('public')->exists($requirement->plantilla_path)) {
                Storage::disk('public')->delete($requirement->plantilla_path);
            }
            $file = $request->file('plantilla');
            $path = $file->store('document_templates', 'public');
            $data['plantilla_path'] = $path;
            $data['plantilla_nombre'] = $file->getClientOriginalName();
            $data['tiene_plantilla'] = true;
        } else {
            if (isset($data['tiene_plantilla']) && !$data['tiene_plantilla']) {
                if ($requirement->plantilla_path && Storage::disk('public')->exists($requirement->plantilla_path)) {
                    Storage::disk('public')->delete($requirement->plantilla_path);
                }
                $data['plantilla_path'] = null;
                $data['plantilla_nombre'] = null;
            }
        }

        $requirement->update($data);
        return response()->json($requirement);
    }

    public function downloadTemplate($id)
    {
        $requirement = DocumentRequirement::findOrFail($id);

        if (!$requirement->plantilla_path || !Storage::disk('public')->exists($requirement->plantilla_path)) {
            return response()->json(['message' => 'El formato o plantilla no existe.'], 404);
        }

        return Storage::disk('public')->download($requirement->plantilla_path, $requirement->plantilla_nombre);
    }

    /**
     * Antes este destroy() borraba el requisito y la FK en cascada de
     * document_request_items.document_requirement_id se llevaba por
     * delante los documentos de TODOS los créditos que lo usaban (en prod,
     * 2026-12-02: 7 créditos, 72 documentos desaparecidos de su Etapa 1).
     * Ahora:
     * - Si algún crédito/solicitud ya lo usa → se DESACTIVA (activo=false)
     *   y se saca de las plantillas, para que no entre en solicitudes
     *   nuevas. Los créditos que ya lo tienen lo conservan intacto.
     *   Decisión de Luis 2026-12-02: desactivar, no bloquear.
     * - Si nadie lo usó nunca → se borra como antes.
     * La FK quedó además en RESTRICT (migración 2026_12_02_100100) como
     * red de seguridad ante cualquier otro camino de borrado.
     */
    public function destroy(Request $request, $id)
    {
        $requirement = DocumentRequirement::findOrFail($id);
        $enUso = DocumentRequestItem::where('document_requirement_id', $requirement->id)->count();

        if ($enUso === 0) {
            // Primero la fila, después el archivo: si entre el count() y el
            // delete() alguien empezó a usarlo, la FK RESTRICT rechaza el
            // borrado y caemos a desactivar — sin haber perdido el archivo.
            $nombre = $requirement->nombre;
            $plantilla = $requirement->plantilla_path;
            try {
                $requirement->delete();
            } catch (QueryException) {
                $enUso = DocumentRequestItem::where('document_requirement_id', $requirement->id)->count();
            }

            if ($enUso === 0) {
                if ($plantilla && Storage::disk('public')->exists($plantilla)) {
                    Storage::disk('public')->delete($plantilla);
                }

                $this->activityLog->registrar(
                    'requisito_documento_eliminado',
                    "Se eliminó el requisito de documento \"{$nombre}\" (no estaba en uso).",
                    Auth::user(),
                    null,
                    ['requirement_id' => (int) $id],
                    $request,
                );

                return response()->json(['message' => 'Requisito de documento eliminado correctamente.', 'desactivado' => false]);
            }
        }

        DB::transaction(function () use ($requirement) {
            $requirement->presets()->detach();
            $requirement->update(['activo' => false]);
        });

        $this->activityLog->registrar(
            'requisito_documento_desactivado',
            "Se desactivó el requisito de documento \"{$requirement->nombre}\" (en uso en {$enUso} documento(s) de solicitudes; no se borró).",
            Auth::user(),
            $requirement,
            ['documentos_en_uso' => $enUso],
            $request,
        );

        return response()->json([
            'message' => "El requisito está en uso en {$enUso} documento(s) de créditos/solicitudes: se desactivó y se retiró de las plantillas, sin borrar los documentos existentes.",
            'desactivado' => true,
            'documentos_en_uso' => $enUso,
        ]);
    }
}
