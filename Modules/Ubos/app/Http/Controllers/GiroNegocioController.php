<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\CatGiroNegocio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GiroNegocioController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CatGiroNegocio::query();

        if ($request->has('activo')) {
            $query->where('activo', $request->boolean('activo'));
        }

        return response()->json($query->orderBy('id')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id'             => 'required|integer|min:1|unique:cat_giros_negocio,id',
            'codigo'         => 'required|string|max:20|unique:cat_giros_negocio,codigo',
            'nombre'         => 'required|string|max:80',
            'unidad_default' => 'required|in:KG,LT,UNIDADES,PESOS',
            'regla_uni'      => 'required|in:PESOS_POR_VOLUMEN,PORCENTAJE_VENTAS',
            'activo'         => 'boolean',
        ]);

        $giro = CatGiroNegocio::create($data);

        return response()->json($giro, 201);
    }

    public function show(CatGiroNegocio $giro): JsonResponse
    {
        return response()->json($giro->load(['empresas', 'unidadesOperativas']));
    }

    public function update(Request $request, CatGiroNegocio $giro): JsonResponse
    {
        $data = $request->validate([
            'codigo'         => ['sometimes', 'string', 'max:20', Rule::unique('cat_giros_negocio', 'codigo')->ignore($giro->id)],
            'nombre'         => 'sometimes|string|max:80',
            'unidad_default' => 'sometimes|in:KG,LT,UNIDADES,PESOS',
            'regla_uni'      => 'sometimes|in:PESOS_POR_VOLUMEN,PORCENTAJE_VENTAS',
            'activo'         => 'boolean',
        ]);

        $giro->update($data);

        return response()->json($giro);
    }

    public function destroy(CatGiroNegocio $giro): JsonResponse
    {
        if ($giro->unidadesOperativas()->exists()) {
            $giro->update(['activo' => false]);
            return response()->json(['message' => 'Giro desactivado porque tiene plantas asociadas.', 'giro' => $giro]);
        }

        $giro->delete();
        return response()->json(['message' => 'Giro eliminado correctamente.']);
    }
}
