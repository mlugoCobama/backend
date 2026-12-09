<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\BalanzaMovimiento;
use Modules\Ubos\Models\CedulaCostoInventario;
use Modules\Ubos\Models\CedulaGastoConciliacion;
use Modules\Ubos\Models\CedulaOtroRubro;
use Modules\Ubos\Models\CedulaVentaDetalle;
use Modules\Ubos\Models\CompraEmbarque;
use Modules\Ubos\Models\PeriodoMensual;
use Modules\Ubos\Services\BalanzaImportService;
use Modules\Ubos\Services\ComprasTransitoService;
use Modules\Ubos\Services\UboCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CedulaCapturaController extends Controller
{
    /**
     * Abre o inicializa un periodo mensual de una Planta y devuelve todas sus cédulas
     * junto con las validaciones de diferencias contra contabilidad (OK / ERROR).
     */
    public function obtenerPeriodo(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'unidad_operativa_id' => 'required|integer|exists:ubos.unidades_operativas,id',
            'anio'                => 'required|integer|min:2020|max:2050',
            'mes'                 => 'required|integer|min:1|max:12',
        ]);

        $periodo = PeriodoMensual::firstOrCreate(
            [
                'unidad_operativa_id' => $validated['unidad_operativa_id'],
                'anio'                => $validated['anio'],
                'mes'                 => $validated['mes'],
            ],
            [
                'giro_id'              => 1,
                'dias_habiles'         => 26,
                'precio_publico_c_iva' => 0,
                'estatus'              => 'ABIERTO',
            ]
        );

        $periodo->load([
            'unidadOperativa.empresa',
            'ventasDetalle',
            'costoInventario',
            'comprasEmbarques.proveedor',
            'gastosConciliacion.concepto',
            'otrosRubros.concepto',
        ]);

        return response()->json([
            'periodo'      => $periodo,
            'validaciones' => $this->calcularValidacionesCuadre($periodo),
        ]);
    }

    /**
     * Carga masiva de la Balanza de Comprobación (soporta archivo CSV subido, texto CSV crudo o arreglo JSON)
     */
    public function importarBalanza(Request $request, PeriodoMensual $periodo, BalanzaImportService $service): JsonResponse
    {
        if ($request->hasFile('archivo_csv')) {
            $request->validate(['archivo_csv' => 'required|file|mimes:csv,txt|max:10240']);
            $contenido = file_get_contents($request->file('archivo_csv')->getRealPath());
            $totalImportadas = $service->importarDesdeCsvTexto($periodo, $contenido);
        } elseif ($request->filled('csv_texto')) {
            $totalImportadas = $service->importarDesdeCsvTexto($periodo, (string) $request->input('csv_texto'));
        } else {
            // Soporta tanto {"movimientos": [...]} como un arreglo JSON directo [...] desde el endpoint de BD
            $filasRaw = $request->has('movimientos') && is_array($request->input('movimientos'))
                ? $request->input('movimientos')
                : (array_is_list($request->all()) ? $request->all() : []);

            $movimientosNormalizados = array_map(function ($item) {
                if (!is_array($item)) {
                    return [];
                }
                return [
                    'cuenta_contable' => (string) ($item['cuenta_contable'] ?? $item['cuentacontable'] ?? ''),
                    'descripcion'     => isset($item['descripcion']) ? (string) $item['descripcion'] : '',
                    'saldo_inicial'   => $item['saldo_inicial'] ?? $item['saldoinicial'] ?? 0,
                    'cargos'          => $item['cargos'] ?? 0,
                    'abonos'          => $item['abonos'] ?? 0,
                    'saldo_final'     => $item['saldo_final'] ?? $item['saldofinal'] ?? 0,
                ];
            }, $filasRaw);

            $validator = validator(
                ['movimientos' => $movimientosNormalizados],
                [
                    'movimientos'                   => 'required|array|min:1',
                    'movimientos.*.cuenta_contable' => 'required|string|max:30',
                    'movimientos.*.descripcion'     => 'nullable|string|max:180',
                    'movimientos.*.saldo_inicial'   => 'nullable|numeric',
                    'movimientos.*.cargos'          => 'nullable|numeric',
                    'movimientos.*.abonos'          => 'nullable|numeric',
                    'movimientos.*.saldo_final'     => 'nullable|numeric',
                ]
            );

            $data = $validator->validate();
            $service->importarYSincronizar($periodo, $data['movimientos']);
            $totalImportadas = count($data['movimientos']);
        }

        $periodoFresca = $periodo->fresh(['unidadOperativa.empresa']);

        return response()->json([
            'message'            => "Balanza importada ({$totalImportadas} cuentas), cédulas sincronizadas y UBO recalculado correctamente.",
            'cuentas_procesadas' => $totalImportadas,
            'periodo'            => $periodoFresca,
            'unidad_operativa'   => $periodoFresca->unidadOperativa,
            'validaciones'       => $this->calcularValidacionesCuadre($periodoFresca),
            'balanza'            => $service->obtenerBalanzaFormateada($periodoFresca),
        ]);
    }

    /**
     * Consulta la Balanza ya sincronizada de un periodo (Unidad Operativa + Año + Mes)
     */
    public function consultarBalanza(Request $request, BalanzaImportService $service): JsonResponse
    {
        $validated = $request->validate([
            'unidad_operativa_id' => 'required|integer|exists:ubos.unidades_operativas,id',
            'anio'                => 'required|integer|min:2020|max:2050',
            'mes'                 => 'required|integer|min:1|max:12',
        ]);

        $periodo = PeriodoMensual::firstOrCreate(
            [
                'unidad_operativa_id' => $validated['unidad_operativa_id'],
                'anio'                => $validated['anio'],
                'mes'                 => $validated['mes'],
            ],
            [
                'giro_id'              => 1,
                'dias_habiles'         => 26,
                'precio_publico_c_iva' => 0,
                'estatus'              => 'ABIERTO',
            ]
        );
    
        $periodo->load('unidadOperativa.empresa');
        $balanza = $service->obtenerBalanzaFormateada($periodo);

        return response()->json([
            'periodo'            => $periodo,
            'unidad_operativa'   => $periodo->unidadOperativa,
            'cuentas_procesadas' => count($balanza),
            'validaciones'       => $this->calcularValidacionesCuadre($periodo),
            'balanza'            => $balanza,
        ]);
    }

    /**
     * Sincroniza la Balanza directamente ejecutando en la conexión `a3`:
     * - `a3web.co_com_balanza_comprobacion` si la Unidad Operativa (o su Empresa) tiene valor en `consolidado`,
     * - `a3web.co_rep_balanza_comprobacion` en caso contrario (o recibiendo `movimientos` si se envían manualmente).
     * Actualiza las Cédulas (Costo, Gastos, Ingresos), recalcula el UBO y devuelve la Balanza para pintarla en pantalla.
     */
    public function sincronizarBalanza(Request $request, BalanzaImportService $service): JsonResponse
    {
        $validated = $request->validate([
            'unidad_operativa_id' => 'required|integer|exists:ubos.unidades_operativas,id',
            'codigo'              => 'nullable|string|max:30',
            'empresa_id'          => 'nullable|integer',
            'consolidado'         => 'nullable|string|max:50',
            'anio'                => 'required|integer|min:2020|max:2050',
            'mes'                 => 'required|integer|min:1|max:12',
            'cuenta_inicial'      => 'nullable|string|max:35',
            'cuenta_final'        => 'nullable|string|max:35',
            'nivel_maximo'        => 'nullable|integer|min:1|max:10',
            'movimientos'         => 'nullable|array',
        ]);

        $periodo = PeriodoMensual::firstOrCreate(
            [
                'unidad_operativa_id' => $validated['unidad_operativa_id'],
                'anio'                => $validated['anio'],
                'mes'                 => $validated['mes'],
            ],
            [
                'giro_id'              => 1,
                'dias_habiles'         => 26,
                'precio_publico_c_iva' => 0,
                'estatus'              => 'ABIERTO',
            ]
        );

        $periodo->load('unidadOperativa.empresa');

        $grupoConsolidado = $periodo->unidadOperativa
            ? $service->resolverGrupoConsolidado($periodo->unidadOperativa, $validated['consolidado'] ?? null)
            : (isset($validated['consolidado']) && trim($validated['consolidado']) !== '' ? trim($validated['consolidado']) : null);

        // Si no se enviaron movimientos en el body, se consulta directo en la BD `a3` con la función de PostgreSQL
        if (!empty($validated['movimientos'])) {
            $service->importarYSincronizar($periodo, $validated['movimientos']);
        } else {
            // Tomar primero el `codigo` enviado desde el select (ej. "12" o "PLANTA_12") o el de la Unidad Operativa
            $codigoRaw = $validated['codigo'] ?? $periodo->unidadOperativa->codigo ?? null;
            $empresaA3Id = ($codigoRaw !== null && is_numeric($codigoRaw))
                ? (int) $codigoRaw
                : (isset($validated['empresa_id']) ? (int) $validated['empresa_id'] : (int) $periodo->unidadOperativa->empresa_id);

            $cuentaInicial = $validated['cuenta_inicial'] ?? '0000-0000-0000-0000-0000';
            $cuentaFinal   = $validated['cuenta_final'] ?? '9999-9999-9999-9999-9999';
            $nivelMaximo   = isset($validated['nivel_maximo']) ? (int) $validated['nivel_maximo'] : 5;

            $service->sincronizarDesdeA3(
                $periodo,
                $empresaA3Id,
                $cuentaInicial,
                $cuentaFinal,
                $nivelMaximo,
                true,
                $grupoConsolidado
            );
        }

        $periodoFresca = $periodo->fresh(['unidadOperativa.empresa']);
        $balanza = $service->obtenerBalanzaFormateada($periodoFresca);

        $mensaje = $grupoConsolidado !== null
            ? "Balanza consolidada (grupo {$grupoConsolidado}) sincronizada desde A3 (" . count($balanza) . ' cuentas), cédulas actualizadas y UBO recalculado correctamente.'
            : 'Balanza sincronizada desde A3 (' . count($balanza) . ' cuentas), cédulas actualizadas y UBO recalculado correctamente.';

        return response()->json([
            'message'            => $mensaje,
            'periodo'            => $periodoFresca,
            'unidad_operativa'   => $periodoFresca->unidadOperativa,
            'modo_balanza'       => $grupoConsolidado !== null ? 'CONSOLIDADA' : 'INDIVIDUAL',
            'consolidado'        => $grupoConsolidado,
            'cuentas_procesadas' => count($balanza),
            'validaciones'       => $this->calcularValidacionesCuadre($periodoFresca),
            'balanza'            => $balanza,
        ]);
    }

    /**
     * Guardar Cédula de Ventas simplificada (retrocompatibilidad)
     */
    public function guardarCedulaVentas(Request $request, PeriodoMensual $periodo, UboCalculatorService $calculator): JsonResponse
    {
        $data = $request->validate([
            'dias_habiles'             => 'required|numeric|min:0|max:31',
            'precio_publico_c_iva'     => 'required|numeric|min:0',
            'venta_informe_diario_vol' => 'required|numeric',
            'total_efe_reporte_pesos'  => 'required|numeric',
            'ventas'                   => 'required|array',
            'ventas.*.rubro_ubo_id'    => 'required|integer|in:2,3,4,5,6,7,9',
            'ventas.*.es_efe'          => 'required|boolean',
            'ventas.*.importe_pesos'   => 'required|numeric',
            'ventas.*.volumen_kg_lt'   => 'required|numeric',
        ]);

        DB::connection('ubos')->transaction(function () use ($periodo, $data) {
            $periodo->update([
                'dias_habiles'             => $data['dias_habiles'],
                'precio_publico_c_iva'     => $data['precio_publico_c_iva'],
                'venta_informe_diario_vol' => $data['venta_informe_diario_vol'],
                'total_efe_reporte_pesos'  => $data['total_efe_reporte_pesos'],
            ]);

            $upserts = [];
            foreach ($data['ventas'] as $v) {
                $upserts[] = [
                    'periodo_id'    => $periodo->id,
                    'rubro_ubo_id'  => $v['rubro_ubo_id'],
                    'es_efe'        => $v['es_efe'],
                    'importe_pesos' => $v['importe_pesos'],
                    'volumen_kg_lt' => $v['volumen_kg_lt'],
                ];
            }

            CedulaVentaDetalle::upsert(
                $upserts,
                ['periodo_id', 'rubro_ubo_id', 'es_efe'],
                ['importe_pesos', 'volumen_kg_lt']
            );
        });

        $calculator->recalcularDesdeMes($periodo->unidad_operativa_id, $periodo->anio, $periodo->mes);

        return response()->json([
            'message'      => 'Cédula de Ventas guardada y UBO actualizado.',
            'validaciones' => $this->calcularValidacionesCuadre($periodo->fresh()),
        ]);
    }

    /**
     * Guardar Cédula de Gastos Operativos y Otros Rubros en conjunto (retrocompatibilidad)
     */
    public function guardarCedulaGastosYOtros(Request $request, PeriodoMensual $periodo, UboCalculatorService $calculator): JsonResponse
    {
        $data = $request->validate([
            'gastos_prorrateados_base'        => 'nullable|numeric',
            'gastos'                          => 'present|array',
            'gastos.*.concepto_id'            => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'gastos.*.ajuste_gastos'          => 'required|numeric',
            'gastos.*.conciliable_ubo'        => 'required|numeric',
            'gastos.*.planeacion_contra'      => 'required|numeric',
            'gastos.*.importe_rt'             => 'required|numeric',
            'otros_rubros'                    => 'present|array',
            'otros_rubros.*.concepto_id'      => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'otros_rubros.*.ajuste_otros'     => 'nullable|numeric',
            'otros_rubros.*.planeacion_favor' => 'nullable|numeric',
            'otros_rubros.*.importe_neto'     => 'required|numeric',
        ]);

        DB::connection('ubos')->transaction(function () use ($periodo, $data) {
            if (array_key_exists('gastos_prorrateados_base', $data) && $data['gastos_prorrateados_base'] !== null) {
                $periodo->update([
                    'gastos_prorrateados_base' => $data['gastos_prorrateados_base'],
                ]);
            }

            foreach ($data['gastos'] as $g) {
                CedulaGastoConciliacion::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => $g['concepto_id']],
                    [
                        'ajuste_gastos'     => $g['ajuste_gastos'],
                        'conciliable_ubo'   => $g['conciliable_ubo'],
                        'planeacion_contra' => $g['planeacion_contra'],
                        'importe_rt'        => $g['importe_rt'],
                    ]
                );
            }

            foreach ($data['otros_rubros'] as $o) {
                CedulaOtroRubro::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => $o['concepto_id']],
                    [
                        'ajuste_otros'     => $o['ajuste_otros'] ?? 0,
                        'planeacion_favor' => $o['planeacion_favor'] ?? 0,
                        'importe_neto'     => $o['importe_neto'],
                    ]
                );
            }
        });

        $calculator->recalcularDesdeMes($periodo->unidad_operativa_id, $periodo->anio, $periodo->mes);

        return response()->json([
            'message'      => 'Cédula de Gastos y Otros Rubros guardada y UBO actualizado.',
            'validaciones' => $this->calcularValidacionesCuadre($periodo->fresh()),
        ]);
    }

    /**
     * Reproduce exactamente las validaciones "OK / ERROR" contra Contabilidad e Informe Diario del Excel.
     */
    public function calcularValidacionesCuadre(PeriodoMensual $periodo): array
    {
        $costo = CedulaCostoInventario::find($periodo->id);
        $costoCalculado = $costo
            ? ($costo->inv_inicial_pesos + $costo->compras_pesos - $costo->notas_credito_pesos - $costo->descuentos_compra_pesos - $costo->autoconsumo_pesos - $costo->inv_final_pesos)
            : 0.0;
        $costoContable = $costo ? $costo->costo_contable_802 : 0.0;
        $difCostoVsContabilidad = round($costoCalculado - $costoContable, 4);

        $volVentasTotal = CedulaVentaDetalle::where('periodo_id', $periodo->id)->sum('volumen_kg_lt');
        $volVentasEfe   = CedulaVentaDetalle::where('periodo_id', $periodo->id)->where('es_efe', true)->sum('volumen_kg_lt');
        $difVolInformeDiario = round(($volVentasTotal - $periodo->venta_informe_diario_vol) - $volVentasEfe, 4);

        return [
            'costo_vs_contabilidad' => [
                'costo_cedula'   => round($costoCalculado, 2),
                'costo_contable' => round($costoContable, 2),
                'diferencia'     => $difCostoVsContabilidad,
                'estatus'        => abs($difCostoVsContabilidad) < 5.0 ? 'OK' : 'ERROR',
            ],
            'volumen_vs_informe_diario' => [
                'volumen_total_cedula' => round($volVentasTotal, 2),
                'volumen_informe'      => round($periodo->venta_informe_diario_vol, 2),
                'volumen_efe'          => round($volVentasEfe, 2),
                'diferencia_neta'      => $difVolInformeDiario,
                'estatus'              => abs($difVolInformeDiario) < 5.0 ? 'OK' : 'ERROR',
            ],
        ];
    }
}
