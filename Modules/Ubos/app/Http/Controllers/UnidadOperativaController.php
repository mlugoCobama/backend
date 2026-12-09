<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\UnidadOperativa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UnidadOperativaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = UnidadOperativa::with(['empresa', 'giro']);

        if ($request->filled('giro_id')) {
            $query->where('giro_id', (int) $request->query('giro_id'));
        }
        if ($request->filled('empresa_id')) {
            $query->where('empresa_id', (int) $request->query('empresa_id'));
        }
        if ($request->has('activo')) {
            $query->where('activo', $request->boolean('activo'));
        }

        return response()->json($query->orderBy('orden_consolidado')->orderBy('nombre')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'empresa_id'            => 'required|integer|exists:empresas,id',
            'giro_id'               => 'required|integer|exists:cat_giros_negocio,id',
            'codigo'                => 'required|string|max:30|unique:unidades_operativas,codigo',
            'nombre'                => 'required|string|max:120',
            'unidad_medida'         => 'required|in:KG,LT,UNIDADES',
            'prefijo_centro_costos' => 'nullable|string|max:20',
            'orden_consolidado'     => 'required|integer|min:1',
            'consolidado'           => 'nullable|string|max:50',
            'activo'                => 'boolean',
        ]);

        $planta = UnidadOperativa::create($data);

        return response()->json($planta->load(['empresa', 'giro']), 201);
    }

    public function show(UnidadOperativa $unidades_operativa): JsonResponse
    {
        return response()->json($unidades_operativa->load(['empresa', 'giro']));
    }

    public function update(Request $request, UnidadOperativa $unidades_operativa): JsonResponse
    {
        $data = $request->validate([
            'empresa_id'            => 'sometimes|integer|exists:empresas,id',
            'giro_id'               => 'sometimes|integer|exists:cat_giros_negocio,id',
            'codigo'                => ['sometimes', 'string', 'max:30', Rule::unique('unidades_operativas', 'codigo')->ignore($unidades_operativa->id)],
            'nombre'                => 'sometimes|string|max:120',
            'unidad_medida'         => 'sometimes|in:KG,LT,UNIDADES',
            'prefijo_centro_costos' => 'nullable|string|max:20',
            'orden_consolidado'     => 'sometimes|integer|min:1',
            'consolidado'           => 'nullable|string|max:50',
            'activo'                => 'boolean',
        ]);

        $unidades_operativa->update($data);

        return response()->json($unidades_operativa->load(['empresa', 'giro']));
    }

    public function destroy(UnidadOperativa $unidades_operativa): JsonResponse
    {
        if ($unidades_operativa->periodos()->exists()) {
            $unidades_operativa->update(['activo' => false]);
            return response()->json(['message' => 'Planta desactivada porque tiene periodos operativos registrados.', 'planta' => $unidades_operativa]);
        }

        $unidades_operativa->delete();
        return response()->json(['message' => 'Planta eliminada correctamente.']);
    }
}
