<?php

namespace App\Http\Controllers;

use App\Models\DocumentPreset;
use App\Services\ActivityLog\ActivityLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DocumentPresetController extends Controller
{
    public function __construct(private ActivityLogService $activityLog)
    {
    }

    public function index()
    {
        return response()->json(DocumentPreset::with('requirements')->orderBy('nombre')->get());
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'nombre' => 'required|string|max:255',
            'descripcion' => 'nullable|string',
            'requirements' => 'required|array',
            'requirements.*' => 'exists:document_requirements,id'
        ]);

        $preset = DocumentPreset::create([
            'nombre' => $data['nombre'],
            'descripcion' => $data['descripcion'] ?? null
        ]);

        $preset->requirements()->attach($data['requirements']);

        return response()->json($preset->load('requirements'), 201);
    }

    public function update(Request $request, $id)
    {
        $preset = DocumentPreset::findOrFail($id);

        $data = $request->validate([
            'nombre' => 'sometimes|required|string|max:255',
            'descripcion' => 'nullable|string',
            'requirements' => 'sometimes|required|array',
            'requirements.*' => 'exists:document_requirements,id'
        ]);

        if (isset($data['nombre'])) {
            $preset->nombre = $data['nombre'];
        }
        if (array_key_exists('descripcion', $data)) {
            $preset->descripcion = $data['descripcion'];
        }
        $preset->save();

        if (isset($data['requirements'])) {
            $preset->requirements()->sync($data['requirements']);
        }

        return response()->json($preset->load('requirements'));
    }

    /**
     * Borrar una plantilla NO toca los documentos de los créditos: al
     * crear una solicitud, los ítems se copian a document_request_items y
     * document_requests.preset_id es nullOnDelete con preset_nombre como
     * snapshot (cubierto por DocumentosCreditoProteccionTest). Solo se
     * agrega la traza de auditoría, que antes no existía (2026-12-02).
     */
    public function destroy(Request $request, $id)
    {
        $preset = DocumentPreset::findOrFail($id);
        $nombre = $preset->nombre;
        $preset->requirements()->detach();
        $preset->delete();

        $this->activityLog->registrar(
            'plantilla_documentos_eliminada',
            "Se eliminó la plantilla de documentos \"{$nombre}\". Los créditos que la usaron conservan sus documentos.",
            Auth::user(),
            null,
            ['preset_id' => (int) $id],
            $request,
        );

        return response()->json(['message' => 'Preset de documentos eliminado correctamente.']);
    }
}
