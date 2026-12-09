<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\CatConceptoCedula;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConceptoCedulaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CatConceptoCedula::with('rubroUbo');

        if ($request->filled('giro_id')) {
            $query->where('giro_id', (int) $request->query('giro_id'));
        }
        if ($request->filled('cedula')) {
            $query->where('cedula', $request->query('cedula'));
        }
        if ($request->filled('rubro_ubo_id')) {
            $query->where('rubro_ubo_id', (int) $request->query('rubro_ubo_id'));
        }

        return response()->json(
            $query->orderBy('cedula')->orderBy('orden_visual')->get()
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id'                  => 'required|integer|min:1|unique:cat_conceptos_cedula,id',
            'giro_id'             => 'required|integer|exists:cat_giros_negocio,id',
            'cedula'              => 'required|in:CEDULA_VENTAS_VALIDACION,CEDULA_OTROS_INGRESOS,CEDULA_COSTO_VALIDACION,CEDULA_GASTOS_OPERATIVOS,CEDULA_GASTOS_RT_EGRESOS,CEDULA_GASTOS_RT_INGRESOS,CEDULA_GASTOS_POST_UBO,CEDULA_OTROS_IMPUESTOS,CEDULA_OTROS_UT_EXTRA,CEDULA_OTROS_RT_NO_UBO,CEDULA_OTROS_PLAN_FAVOR,CEDULA_OTROS_PLAN_CONTRA',
            'codigo_cuenta'       => 'nullable|string|max:30',
            'nombre'              => 'required|string|max:120',
            'rubro_ubo_id'        => 'nullable|integer|exists:cat_rubros_ubo,id',
            'naturaleza_contable' => 'required|in:CARGO_MAS_ABONO_MENOS,ABONO_MAS_CARGO_MENOS,SALDO_FINAL,MANUAL',
            'concepto_espejo_id'  => 'nullable|integer|exists:cat_conceptos_cedula,id',
            'orden_visual'        => 'required|integer|min:1',
        ]);

        $concepto = CatConceptoCedula::create($data);

        return response()->json($concepto->load('rubroUbo'), 201);
    }

    public function show(CatConceptoCedula $conceptos_cedula): JsonResponse
    {
        return response()->json($conceptos_cedula->load('rubroUbo'));
    }

    public function update(Request $request, CatConceptoCedula $conceptos_cedula): JsonResponse
    {
        $data = $request->validate([
            'giro_id'             => 'sometimes|integer|exists:cat_giros_negocio,id',
            'cedula'              => 'sometimes|in:CEDULA_VENTAS_VALIDACION,CEDULA_OTROS_INGRESOS,CEDULA_COSTO_VALIDACION,CEDULA_GASTOS_OPERATIVOS,CEDULA_GASTOS_RT_EGRESOS,CEDULA_GASTOS_RT_INGRESOS,CEDULA_GASTOS_POST_UBO,CEDULA_OTROS_IMPUESTOS,CEDULA_OTROS_UT_EXTRA,CEDULA_OTROS_RT_NO_UBO,CEDULA_OTROS_PLAN_FAVOR,CEDULA_OTROS_PLAN_CONTRA',
            'codigo_cuenta'       => 'nullable|string|max:30',
            'nombre'              => 'sometimes|string|max:120',
            'rubro_ubo_id'        => 'nullable|integer|exists:cat_rubros_ubo,id',
            'naturaleza_contable' => 'sometimes|in:CARGO_MAS_ABONO_MENOS,ABONO_MAS_CARGO_MENOS,SALDO_FINAL,MANUAL',
            'concepto_espejo_id'  => 'nullable|integer|exists:cat_conceptos_cedula,id',
            'orden_visual'        => 'sometimes|integer|min:1',
        ]);

        $conceptos_cedula->update($data);

        return response()->json($conceptos_cedula->load('rubroUbo'));
    }

    public function destroy(CatConceptoCedula $conceptos_cedula): JsonResponse
    {
        $conceptos_cedula->delete();
        return response()->json(['message' => 'Concepto de cédula eliminado correctamente.']);
    }
}
