<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Services\UboReportQueryService;
use Modules\Ubos\Services\UboCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReporteUboController extends Controller
{
    /**
     * GET /api/ubo/reportes/consolidado-plantas?giro_id=1&anio=2026&mes=9
     * Devuelve la Sábana Consolidada de las 14 Plantas (Mes + Acumulado + Gran Total) en < 5ms.
     */
    public function consolidadoMultiPlanta(Request $request, UboReportQueryService $queryService): JsonResponse
    {
        $validated = $request->validate([
            'giro_id' => 'nullable|integer|exists:ubos.cat_giros_negocio,id',
            'anio'    => 'required|integer|min:2020|max:2050',
            'mes'     => 'required|integer|min:1|max:12',
        ]);

        $resultado = $queryService->obtenerConsolidadoMultiPlanta(
            (int) ($validated['giro_id'] ?? 1),
            (int) $validated['anio'],
            (int) $validated['mes']
        );

        return response()->json($resultado);
    }

    /**
     * GET /api/ubo/reportes/sabana-anual/{unidadOperativaId}?anio=2026&recalcular=0
     * Devuelve los 12 meses (Mensual + Acumulado + Promedio) de una Planta en específico.
     */
    public function sabanaAnualPlanta(Request $request, int $unidadOperativaId, UboReportQueryService $queryService): JsonResponse
    {
        $validated = $request->validate([
            'anio'       => 'required|integer|min:2020|max:2050',
            'recalcular' => 'nullable|boolean',
        ]);

        return response()->json(
            $queryService->obtenerSabanaAnualPlanta(
                $unidadOperativaId,
                (int) $validated['anio'],
                $request->boolean('recalcular')
            )
        );
    }

    /**
     * GET /api/ubo/reportes/comparativo/{unidadOperativaId}?anio=2026&mes=9&tipo=MES_ANTERIOR&recalcular=0
     * Devuelve el comparativo "UBO MES VS MES ANTERIOR" (o vs Mismo Mes del Año Anterior).
     */
    public function comparativoPlanta(Request $request, int $unidadOperativaId, UboReportQueryService $queryService): JsonResponse
    {
        $validated = $request->validate([
            'anio'       => 'required|integer|min:2020|max:2050',
            'mes'        => 'required|integer|min:1|max:12',
            'tipo'       => 'nullable|string|in:MES_ANTERIOR,ANIO_ANTERIOR,ACUMULADO',
            'recalcular' => 'nullable|boolean',
        ]);

        return response()->json(
            $queryService->obtenerComparativoPlanta(
                $unidadOperativaId,
                (int) $validated['anio'],
                (int) $validated['mes'],
                $validated['tipo'] ?? 'MES_ANTERIOR',
                $request->boolean('recalcular')
            )
        );
    }

    /**
     * POST /api/ubo/reportes/recalcular/{unidadOperativaId}
     * Fuerza el recálculo completo de la cascada UBO para el año/mes indicado y devuelve el comparativo actualizado.
     */
    public function recalcularPlanta(
        Request $request,
        int $unidadOperativaId,
        UboCalculatorService $calculator,
        UboReportQueryService $queryService
    ): JsonResponse {
        $validated = $request->validate([
            'anio' => 'required|integer|min:2020|max:2050',
            'mes'  => 'required|integer|min:1|max:12',
            'tipo' => 'nullable|string|in:MES_ANTERIOR,ANIO_ANTERIOR,ACUMULADO',
        ]);

        $anio = (int) $validated['anio'];
        $mes  = (int) $validated['mes'];
        $tipo = $validated['tipo'] ?? 'MES_ANTERIOR';

        // Asegurar que exista al menos el periodo actual para que el calculador lo procese
        \Modules\Ubos\Models\PeriodoMensual::firstOrCreate(
            [
                'unidad_operativa_id' => $unidadOperativaId,
                'anio'                => $anio,
                'mes'                 => $mes,
            ],
            [
                'giro_id'              => 1,
                'dias_habiles'         => 26,
                'precio_publico_c_iva' => 0,
                'estatus'              => 'ABIERTO',
            ]
        );

        if ($tipo === 'ANIO_ANTERIOR' || $mes === 1) {
            $calculator->recalcularDesdeMes($unidadOperativaId, $anio - 1, 1);
        }
        $calculator->recalcularDesdeMes($unidadOperativaId, $anio, 1);

        $comparativo = $queryService->obtenerComparativoPlanta(
            $unidadOperativaId,
            $anio,
            $mes,
            $tipo,
            false
        );

        return response()->json([
            'message'     => 'Cascada UBO recalculada exitosamente desde las cédulas del periodo.',
            'comparativo' => $comparativo,
        ]);
    }

    /**
     * GET /api/ubo/reportes/drill-down/{unidadOperativaId}/{rubroId}?anio=2026&mes=9
     * Devuelve la radiografía completa (Cédula + Cuentas Contables + Ajustes + Subcuentas de Balanza)
     * que integran cualquier cifra del reporte UBO.
     */
    public function drillDownRubro(
        Request $request,
        int $unidadOperativaId,
        int $rubroId,
        UboReportQueryService $queryService
    ): JsonResponse {
        $validated = $request->validate([
            'anio' => 'required|integer|min:2020|max:2050',
            'mes'  => 'required|integer|min:1|max:12',
        ]);

        return response()->json(
            $queryService->obtenerDrillDownRubro(
                $unidadOperativaId,
                (int) $validated['anio'],
                (int) $validated['mes'],
                $rubroId
            )
        );
    }

    /**
     * GET /api/ubo/reportes/dashboard-direccion?giro_id=1&anio=2026&mes=9&unidad_operativa_id=&tipo_comparativo=MES_ANTERIOR
     * Devuelve el Dashboard Ejecutivo de Dirección con los 6 KPIs principales,
     * tendencia anual, Vista Operativa (Volumen/Canales/Flota/Benchmarking) y
     * Vista Administrativa (Cascada/Pareto Gastos/Abasto/Conciliación).
     */
    public function dashboardDireccion(Request $request, UboReportQueryService $queryService): JsonResponse
    {
        $validated = $request->validate([
            'giro_id'             => 'nullable|integer|exists:ubos.cat_giros_negocio,id',
            'anio'                => 'required|integer|min:2020|max:2050',
            'mes'                 => 'required|integer|min:1|max:12',
            'unidad_operativa_id' => 'nullable|integer|min:0',
            'tipo_comparativo'    => 'nullable|string|in:MES_ANTERIOR,ANIO_ANTERIOR',
        ]);

        $unidadOperativaId = !empty($validated['unidad_operativa_id'])
            ? (int) $validated['unidad_operativa_id']
            : null;

        return response()->json(
            $queryService->obtenerDashboardDireccion(
                (int) ($validated['giro_id'] ?? 1),
                (int) $validated['anio'],
                (int) $validated['mes'],
                $unidadOperativaId,
                $validated['tipo_comparativo'] ?? 'MES_ANTERIOR'
            )
        );
    }
}
