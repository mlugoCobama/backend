<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\Empresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmpresaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Empresa::with('giro')->withCount('unidadesOperativas');

        if ($request->filled('giro_id')) {
            $query->where('giro_id', (int) $request->query('giro_id'));
        }
        if ($request->has('activo')) {
            $query->where('activo', $request->boolean('activo'));
        }

        return response()->json($query->orderBy('razon_social')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'giro_id'      => 'required|integer|exists:cat_giros_negocio,id',
            'codigo'       => 'required|string|max:20|unique:empresas,codigo',
            'razon_social' => 'required|string|max:150',
            'rfc'          => 'nullable|string|max:13',
            'consolidado'  => 'nullable|string|max:50',
            'activo'       => 'boolean',
        ]);

        $empresa = Empresa::create($data);

        return response()->json($empresa->load('giro'), 201);
    }

    public function show(Empresa $empresa): JsonResponse
    {
        return response()->json($empresa->load(['giro', 'unidadesOperativas']));
    }

    public function update(Request $request, Empresa $empresa): JsonResponse
    {
        $data = $request->validate([
            'giro_id'      => 'sometimes|integer|exists:cat_giros_negocio,id',
            'codigo'       => ['sometimes', 'string', 'max:20', Rule::unique('empresas', 'codigo')->ignore($empresa->id)],
            'razon_social' => 'sometimes|string|max:150',
            'rfc'          => 'nullable|string|max:13',
            'consolidado'  => 'nullable|string|max:50',
            'activo'       => 'boolean',
        ]);

        $empresa->update($data);

        return response()->json($empresa->load('giro'));
    }

    public function destroy(Empresa $empresa): JsonResponse
    {
        if ($empresa->unidadesOperativas()->exists()) {
            $empresa->update(['activo' => false]);
            return response()->json(['message' => 'Empresa desactivada porque tiene unidades operativas asociadas.', 'empresa' => $empresa]);
        }

        $empresa->delete();
        return response()->json(['message' => 'Empresa eliminada correctamente.']);
    }
}
