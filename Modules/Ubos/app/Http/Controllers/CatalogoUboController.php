<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\CatConceptoCedula;
use Modules\Ubos\Models\CatGiroNegocio;
use Modules\Ubos\Models\CatProveedorGas;
use Modules\Ubos\Models\CatRubroUbo;
use Modules\Ubos\Models\UnidadOperativa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CatalogoUboController extends Controller
{
    /**
     * Devuelve todos los catálogos maestros de un Giro (por defecto 1 = Gaseras)
     * para que Angular los cargue en memoria al iniciar la aplicación.
     */
    public function index(Request $request): JsonResponse
    {
        $giroId = (int) $request->query('giro_id', 1);

        return response()->json([
            'giros'            => CatGiroNegocio::where('activo', true)->get(),
            'plantas'          => UnidadOperativa::with('empresa')
                ->where('giro_id', $giroId)
                ->where('activo', true)
                ->orderBy('orden_consolidado')
                ->get(),
            'rubros_ubo'       => CatRubroUbo::where('giro_id', $giroId)
                ->orderBy('orden_visual')
                ->get(),
            'proveedores_gas'  => CatProveedorGas::where('giro_id', $giroId)
                ->where('activo', true)
                ->orderBy('orden_visual')
                ->get(),
            'conceptos_cedula' => CatConceptoCedula::where('giro_id', $giroId)
                ->orderBy('cedula')
                ->orderBy('orden_visual')
                ->get()
                ->groupBy('cedula'),
        ]);
    }
}
