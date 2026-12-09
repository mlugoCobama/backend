<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\CatRubroUbo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class RubroUboController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = CatRubroUbo::query();

        if ($request->filled('giro_id')) {
            $query->where('giro_id', (int) $request->query('giro_id'));
        }
        if ($request->filled('seccion')) {
            $query->where('seccion', $request->query('seccion'));
        }
        if ($request->filled('tipo_renglon')) {
            $query->where('tipo_renglon', $request->query('tipo_renglon'));
        }

        return response()->json($query->orderBy('orden_visual')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id'              => 'required|integer|min:1|unique:cat_rubros_ubo,id',
            'giro_id'         => 'required|integer|exists:cat_giros_negocio,id',
            'codigo_bd_excel' => 'nullable|integer',
            'clave'           => [
                'required', 'string', 'max:40',
                Rule::unique('cat_rubros_ubo', 'clave')->where('giro_id', $request->input('giro_id')),
            ],
            'nombre'          => 'required|string|max:100',
            'seccion'         => 'required|string',
            'tipo_renglon'    => 'required|in:CAPTURA_O_CEDULA,SUBTOTAL_SECCION,TOTAL_CASCADA,KPI_ENCABEZADO,PROVEEDOR_DESGLOSE',
            'signo'           => 'required|string|max:3',
            'maneja_volumen'  => 'required|boolean',
            'denominador_uni' => 'required|in:VOLUMEN_PROPIO,SUBTOTAL_VENTAS_VOL,DIAS_MES,NINGUNO',
            'modo_acumulado'  => 'required|in:SUMA,SALDO_ENERO,SALDO_ACTUAL,FORMULA_CASCADA',
            'orden_visual'    => 'required|integer|min:1',
        ]);

        $rubro = CatRubroUbo::create($data);

        return response()->json($rubro, 201);
    }

    public function show(CatRubroUbo $rubros_ubo): JsonResponse
    {
        return response()->json($rubros_ubo);
    }

    public function update(Request $request, CatRubroUbo $rubros_ubo): JsonResponse
    {
        $giroId = $request->input('giro_id', $rubros_ubo->giro_id);

        $data = $request->validate([
            'giro_id'         => 'sometimes|integer|exists:cat_giros_negocio,id',
            'codigo_bd_excel' => 'nullable|integer',
            'clave'           => [
                'sometimes', 'string', 'max:40',
                Rule::unique('cat_rubros_ubo', 'clave')->where('giro_id', $giroId)->ignore($rubros_ubo->id),
            ],
            'nombre'          => 'sometimes|string|max:100',
            'seccion'         => 'sometimes|string',
            'tipo_renglon'    => 'sometimes|in:CAPTURA_O_CEDULA,SUBTOTAL_SECCION,TOTAL_CASCADA,KPI_ENCABEZADO,PROVEEDOR_DESGLOSE',
            'signo'           => 'sometimes|string|max:3',
            'maneja_volumen'  => 'sometimes|boolean',
            'denominador_uni' => 'sometimes|in:VOLUMEN_PROPIO,SUBTOTAL_VENTAS_VOL,DIAS_MES,NINGUNO',
            'modo_acumulado'  => 'sometimes|in:SUMA,SALDO_ENERO,SALDO_ACTUAL,FORMULA_CASCADA',
            'orden_visual'    => 'sometimes|integer|min:1',
        ]);

        $rubros_ubo->update($data);

        return response()->json($rubros_ubo);
    }

    public function destroy(CatRubroUbo $rubros_ubo): JsonResponse
    {
        $rubros_ubo->delete();
        return response()->json(['message' => 'Rubro UBO eliminado correctamente.']);
    }
}
