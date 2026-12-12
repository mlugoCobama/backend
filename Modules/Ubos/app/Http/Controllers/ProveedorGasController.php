<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\CatProveedorGas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProveedorGasController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CatProveedorGas::with('rubroUbo');

        if ($request->filled('giro_id')) {
            $query->where('giro_id', (int) $request->query('giro_id'));
        }
        if ($request->filled('tipo_compra')) {
            $query->where('tipo_compra', $request->query('tipo_compra'));
        }
        if ($request->has('activo')) {
            $query->where('activo', $request->boolean('activo'));
        }

        return response()->json($query->orderBy('orden_visual')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id'                     => 'required|integer|min:1|unique:cat_proveedores_gas,id',
            'giro_id'                => 'required|integer|exists:cat_giros_negocio,id',
            'clave'                  => 'required|string|max:30|unique:cat_proveedores_gas,clave',
            'nombre'                 => 'required|string|max:100',
            'tipo_compra'            => 'required|in:INVALLE_SONI,TERCERO,INTERCOMPANIA',
            'cuenta_pasivo_contable' => 'nullable|string|max:30',
            'rubro_ubo_id'           => 'required|integer|exists:cat_rubros_ubo,id',
            'orden_visual'           => 'required|integer|min:1',
            'activo'                 => 'boolean',
        ]);

        $proveedor = CatProveedorGas::create($data);

        return response()->json($proveedor->load('rubroUbo'), 201);
    }

    public function show(CatProveedorGas $proveedores_ga): JsonResponse
    {
        return response()->json($proveedores_ga->load('rubroUbo'));
    }

    public function update(Request $request, CatProveedorGas $proveedores_ga): JsonResponse
    {
        $data = $request->validate([
            'giro_id'                => 'sometimes|integer|exists:cat_giros_negocio,id',
            'clave'                  => ['sometimes', 'string', 'max:30', Rule::unique('cat_proveedores_gas', 'clave')->ignore($proveedores_ga->id)],
            'nombre'                 => 'sometimes|string|max:100',
            'tipo_compra'            => 'sometimes|in:INVALLE_SONI,TERCERO,INTERCOMPANIA',
            'cuenta_pasivo_contable' => 'nullable|string|max:30',
            'rubro_ubo_id'           => 'sometimes|integer|exists:cat_rubros_ubo,id',
            'orden_visual'           => 'sometimes|integer|min:1',
            'activo'                 => 'boolean',
        ]);

        $proveedores_ga->update($data);

        return response()->json($proveedores_ga->load('rubroUbo'));
    }

    public function destroy(CatProveedorGas $proveedores_ga): JsonResponse
    {
        $proveedores_ga->update(['activo' => false]);
        return response()->json(['message' => 'Proveedor desactivado correctamente.', 'proveedor' => $proveedores_ga]);
    }
}
