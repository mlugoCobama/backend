<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\BalanzaMovimiento;
use Modules\Ubos\Models\CedulaOtroRubro;
use Modules\Ubos\Models\CedulaVentaDetalle;
use Modules\Ubos\Models\PeriodoMensual;
use Modules\Ubos\Services\UboCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CedulaIngresosController extends Controller
{
    /**
     * GET /api/ubo/periodos/cedula-ingresos?unidad_operativa_id=1&anio=2026&mes=1
     * Obtiene la Cédula de Ingresos (hoja c-ingresos: VENTAS y OTROS INGRESOS).
     */
    public function show(Request $request): JsonResponse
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

        $periodo->load(['unidadOperativa.empresa']);

        return response()->json($this->construirPayload($periodo));
    }

    /**
     * PUT /api/ubo/periodos/{periodo}/cedula-ingresos
     * Guarda la Cédula de Ingresos completa (Parámetros, Ventas Normales, EFE, Intercias y Otros Ingresos 0704),
     * sincroniza el espejo de Planeación a Favor (ej. 0704-0005 -> Concepto 434) y recalcula el UBO.
     */
    public function update(Request $request, PeriodoMensual $periodo, UboCalculatorService $calculator): JsonResponse
    {
        $data = $request->validate([
            'dias_habiles'                           => 'required|numeric|min:0|max:31',
            'precio_publico_c_iva'                   => 'required|numeric|min:0',
            'ingreso_pago_coms_rt'                   => 'nullable|numeric',
            'total_efe_segun_reporte'                => 'nullable|numeric',
            'ventas_intercias_plan_favor'            => 'nullable|numeric',
            'venta_informe_diario_vol'               => 'required|numeric',
            'ventas'                                 => 'required|array',
            'ventas.*.rubro_ubo_id'                  => 'required|integer|in:2,3,4,5,6,7,9',
            'ventas.*.es_efe'                        => 'required|boolean',
            'ventas.*.importe_pesos'                 => 'required|numeric',
            'ventas.*.volumen_kg_lt'                 => 'required|numeric',
            'otros_ingresos'                         => 'present|array',
            'otros_ingresos.*.concepto_id'           => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'otros_ingresos.*.contable'              => 'nullable|numeric',
            'otros_ingresos.*.ajuste_otros_ingresos' => 'nullable|numeric',
            'otros_ingresos.*.plan_a_favor'          => 'nullable|numeric',
        ]);

        DB::connection('ubos')->transaction(function () use ($periodo, $data) {
            // 1. Actualizar parámetros del mes en periodos_mensuales
            $periodo->update([
                'dias_habiles'                 => (float) $data['dias_habiles'],
                'precio_publico_c_iva'         => (float) $data['precio_publico_c_iva'],
                'ingreso_pago_coms_rt'         => (float) ($data['ingreso_pago_coms_rt'] ?? 0.0),
                'total_efe_reporte_validacion' => (float) ($data['total_efe_segun_reporte'] ?? 0.0),
                'ventas_intercias_plan_favor'  => (float) ($data['ventas_intercias_plan_favor'] ?? 0.0),
                'venta_informe_diario_vol'     => (float) $data['venta_informe_diario_vol'],
            ]);

            // 2. Guardar detalle de Ventas (Normales, EFE e Intercias)
            $upsertsVentas = [];
            foreach ($data['ventas'] as $v) {
                $upsertsVentas[] = [
                    'periodo_id'    => $periodo->id,
                    'rubro_ubo_id'  => (int) $v['rubro_ubo_id'],
                    'es_efe'        => (bool) $v['es_efe'],
                    'importe_pesos' => (float) $v['importe_pesos'],
                    'volumen_kg_lt' => (float) $v['volumen_kg_lt'],
                ];
            }

            if (!empty($upsertsVentas)) {
                CedulaVentaDetalle::upsert(
                    $upsertsVentas,
                    ['periodo_id', 'rubro_ubo_id', 'es_efe'],
                    ['importe_pesos', 'volumen_kg_lt']
                );
            }

            // 3. Guardar Otros Ingresos (Conceptos 511..517) y sincronizar espejo en Planeación a Favor
            $saldosBalanza = BalanzaMovimiento::where('periodo_id', $periodo->id)
                ->whereIn('cuenta_contable', [
                    '0704-0001', '0704-0002', '0704-0003', '0704-0004',
                    '0704-0005', '0704-0006', '0704-0007', '0704-0009',
                ])
                ->get()
                ->keyBy('cuenta_contable');

            $conceptosCatalogo = DB::connection('ubos')
                ->table('cat_conceptos_cedula')
                ->where('giro_id', $periodo->giro_id)
                ->where('cedula', 'CEDULA_OTROS_INGRESOS')
                ->get()
                ->keyBy('id');

            $existentesOtros = CedulaOtroRubro::where('periodo_id', $periodo->id)
                ->get()
                ->keyBy('concepto_id');

            // Mapa de espejo entre Otros Ingresos (511..517) y Planeación a Favor (431..442) en C-Otros
            $mapaEspejoPlanFavor = [
                512 => 432, // 0704-0003 VENTA DE ACTIVO FIJO -> 432 VENTAS DE ACTIVO
                514 => 434, // 0704-0005 OTROS INGRESOS       -> 434 OTROS INGRESOS ($30,000.00 mensuales)
            ];

            foreach ($data['otros_ingresos'] as $oi) {
                $conceptoId = (int) $oi['concepto_id'];
                $cat = $conceptosCatalogo->get($conceptoId);
                if (!$cat) {
                    continue;
                }

                $actual = $existentesOtros->get($conceptoId);
                $importeContable = $actual ? (float) $actual->importe_contable : 0.0;

                if (!$actual && $cat->codigo_cuenta) {
                    $cta = $cat->codigo_cuenta;
                    if ($saldosBalanza->has($cta)) {
                        $mov = $saldosBalanza->get($cta);
                        $importeContable = (float) $mov->abonos - (float) $mov->cargos;
                    }
                    if ($cta === '0704-0005' && $saldosBalanza->has('0704-0007')) {
                        $movArr = $saldosBalanza->get('0704-0007');
                        $importeContable += ((float) $movArr->abonos - (float) $movArr->cargos);
                    }
                }

                if (isset($oi['contable'])) {
                    $importeContable = (float) $oi['contable'];
                }

                $ajuste    = (float) ($oi['ajuste_otros_ingresos'] ?? 0.0);
                $planFavor = (float) ($oi['plan_a_favor'] ?? 0.0);
                $neto      = round($importeContable + $ajuste - $planFavor, 4);

                CedulaOtroRubro::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                    [
                        'importe_contable' => $importeContable,
                        'ajuste_otros'     => $ajuste,
                        'planeacion_favor' => $planFavor,
                        'importe_neto'     => $neto,
                    ]
                );

                // Sincronizar automáticamente con el renglón espejo de Planeación a Favor (Rubro 40)
                if (isset($mapaEspejoPlanFavor[$conceptoId])) {
                    $espejoId = $mapaEspejoPlanFavor[$conceptoId];
                    CedulaOtroRubro::updateOrCreate(
                        ['periodo_id' => $periodo->id, 'concepto_id' => $espejoId],
                        [
                            'importe_contable' => 0.0,
                            'ajuste_otros'     => 0.0,
                            'planeacion_favor' => 0.0,
                            'importe_neto'     => $planFavor,
                        ]
                    );
                }
            }
        });

        $calculator->recalcularDesdeMes($periodo->unidad_operativa_id, $periodo->anio, $periodo->mes);

        $periodoFresca = $periodo->fresh(['unidadOperativa.empresa']);

        return response()->json([
            'message'         => 'Cédula de Ingresos guardada y cascada UBO recalculada correctamente.',
            'cedula_ingresos' => $this->construirPayload($periodoFresca),
        ]);
    }

    /**
     * Construye la estructura completa de la hoja c-ingresos (VENTAS y OTROS INGRESOS).
     */
    public function construirPayload(PeriodoMensual $periodo): array
    {
        $db = DB::connection('ubos');

        $diasHabiles      = round((float) $periodo->dias_habiles, 2);
        $precioConIva     = round((float) $periodo->precio_publico_c_iva, 4);
        $precioSinIva     = $precioConIva > 0 ? round($precioConIva / 1.16, 6) : 0.0;
        $ingresoComsRt    = round((float) ($periodo->ingreso_pago_coms_rt ?? 0.0), 2);
        $interciasPlanFav = round((float) ($periodo->ventas_intercias_plan_favor ?? 0.0), 2);
        $ventaInformeVol  = round((float) $periodo->venta_informe_diario_vol, 2);

        // 1. Traer ventas capturadas en cedula_ventas_detalle
        $ventasExistentes = CedulaVentaDetalle::where('periodo_id', $periodo->id)->get();
        $mapaVentas = [];
        foreach ($ventasExistentes as $v) {
            $key = $v->rubro_ubo_id . '_' . ($v->es_efe ? '1' : '0');
            $mapaVentas[$key] = $v;
        }

        $canalesBase = [
            ['rubro_ubo_id' => 2, 'clave' => 'EST_NORMAL',  'nombre' => 'Estacionario Normal.'],
            ['rubro_ubo_id' => 3, 'clave' => 'EST_DESC',    'nombre' => 'Estacionario con Desc.'],
            ['rubro_ubo_id' => 4, 'clave' => 'CARBURACION', 'nombre' => 'Carburación'],
            ['rubro_ubo_id' => 5, 'clave' => 'PORTATIL',    'nombre' => 'Portátil'],
        ];

        // A. Ventas Normales (es_efe = false): Calidad de Venta (%) se divide entre Precio Público SIN IVA
        $ventasNormales = [];
        $subNormalPesos = 0.0;
        $subNormalVol   = 0.0;

        foreach ($canalesBase as $canal) {
            $rId  = $canal['rubro_ubo_id'];
            $item = $mapaVentas[$rId . '_0'] ?? null;
            $imp  = $item ? round((float) $item->importe_pesos, 2) : 0.0;
            $vol  = $item ? round((float) $item->volumen_kg_lt, 2) : 0.0;
            $uni  = $vol != 0.0 ? round($imp / $vol, 6) : 0.0;
            $cal  = $precioSinIva > 0.0 ? round($uni / $precioSinIva, 6) : 0.0;

            $subNormalPesos += $imp;
            $subNormalVol   += $vol;

            $ventasNormales[] = [
                'rubro_ubo_id'  => $rId,
                'es_efe'        => false,
                'concepto'      => $canal['nombre'],
                'importe_pesos' => $imp,
                'volumen_kg_lt' => $vol,
                'unitario'      => $uni,
                'calidad_vta'   => $cal,
            ];
        }

        $subNormalPesos = round($subNormalPesos, 2);
        $subNormalVol   = round($subNormalVol, 2);
        $subNormalUni   = $subNormalVol != 0.0 ? round($subNormalPesos / $subNormalVol, 6) : 0.0;
        $subNormalCal   = $precioSinIva > 0.0 ? round($subNormalUni / $precioSinIva, 6) : 0.0;

        // B. Cuadre Ventas Normales vs Contabilidad (804, 0702-0001, 0702-0002)
        $saldosBalanza = BalanzaMovimiento::where('periodo_id', $periodo->id)
            ->whereIn('cuenta_contable', [
                '804', '0702-0001', '0702-0002', '0702-8000',
                '704', '0704-0001', '0704-0002', '0704-0003', '0704-0004', '0704-0005', '0704-0006', '0704-0007', '0704-0009',
            ])
            ->get()
            ->keyBy('cuenta_contable');

        $cta804       = $saldosBalanza->get('804');
        $cta0702_1    = $saldosBalanza->get('0702-0001');
        $cta0702_2    = $saldosBalanza->get('0702-0002');
        $cta0702_8000 = $saldosBalanza->get('0702-8000');

        $desctosBonif804    = $cta804 ? round((float) $cta804->cargos - (float) $cta804->abonos, 2) : 0.0;
        $ingresosGasContado = $cta0702_1 ? round((float) $cta0702_1->abonos - (float) $cta0702_1->cargos, 2) : 0.0;
        $ingresosGasCredito = $cta0702_2 ? round((float) $cta0702_2->abonos - (float) $cta0702_2->cargos, 2) : 0.0;
        $difVentasContable  = round(
            $subNormalPesos + $ingresoComsRt + $desctosBonif804 - $ingresosGasContado - $ingresosGasCredito,
            2
        );

        // C. Ventas EFE (es_efe = true): Calidad de Venta (%) de EFE se divide entre Precio Público CON IVA
        $ventasEfe = [];
        $subEfePesos = 0.0;
        $subEfeVol   = 0.0;

        foreach ($canalesBase as $canal) {
            $rId  = $canal['rubro_ubo_id'];
            $item = $mapaVentas[$rId . '_1'] ?? null;
            $imp  = $item ? round((float) $item->importe_pesos, 2) : 0.0;
            $vol  = $item ? round((float) $item->volumen_kg_lt, 2) : 0.0;
            $uni  = $vol != 0.0 ? round($imp / $vol, 6) : 0.0;
            $cal  = $precioConIva > 0.0 ? round($uni / $precioConIva, 6) : 0.0;

            $subEfePesos += $imp;
            $subEfeVol   += $vol;

            $ventasEfe[] = [
                'rubro_ubo_id'  => $rId,
                'es_efe'        => true,
                'concepto'      => $canal['nombre'] . ' (EFE)',
                'importe_pesos' => $imp,
                'volumen_kg_lt' => $vol,
                'unitario'      => $uni,
                'calidad_vta'   => $cal,
            ];
        }

        $subEfePesos = round($subEfePesos, 2);
        $subEfeVol   = round($subEfeVol, 2);
        $subEfeUni   = $subEfeVol != 0.0 ? round($subEfePesos / $subEfeVol, 6) : 0.0;
        $subEfeCal   = $precioConIva > 0.0 ? round($subEfeUni / $precioConIva, 6) : 0.0;

        $totalEfeSegunReporte = round(
            (float) ($periodo->total_efe_reporte_validacion != 0
                ? $periodo->total_efe_reporte_validacion
                : $subEfePesos),
            2
        );
        $difEfeReporte = round($subEfePesos - $totalEfeSegunReporte, 2);

        // D. Ventas Intercompañías (Rubro 9, es_efe = false)
        $itemIntercias  = $mapaVentas['9_0'] ?? null;
        $interciasPesos = $itemIntercias ? round((float) $itemIntercias->importe_pesos, 2) : 0.0;
        $interciasVol   = $itemIntercias ? round((float) $itemIntercias->volumen_kg_lt, 2) : 0.0;
        $interciasUni   = $interciasVol != 0.0 ? round($interciasPesos / $interciasVol, 6) : 0.0;
        $interciasCal   = $precioSinIva > 0.0 ? round($interciasUni / $precioSinIva, 6) : 0.0;

        $ventasInterciasContable = $cta0702_8000 ? round((float) $cta0702_8000->abonos - (float) $cta0702_8000->cargos, 2) : 0.0;
        $difInterciasContable    = round($interciasPesos + $interciasPlanFav - $ventasInterciasContable, 2);

        // E. Cuadre de Volumen Total vs Informe Diario
        $totalVentaVol       = round($subNormalVol + $subEfeVol + $interciasVol, 2);
        $difInformeDiarioRto = round($totalVentaVol - $ventaInformeVol, 2);
        $difContraVolEfe     = round($difInformeDiarioRto - $subEfeVol, 2);

        // F. Sección OTROS INGRESOS (Conceptos 511..516 -> Rubro 11 Varios; Concepto 517 -> Rubro 10 Productos Financieros)
        $conceptosOtros = $db->table('cat_conceptos_cedula as c')
            ->leftJoin('cedula_otros_rubros as o', function ($join) use ($periodo) {
                $join->on('o.concepto_id', '=', 'c.id')
                     ->where('o.periodo_id', '=', $periodo->id);
            })
            ->where('c.giro_id', $periodo->giro_id)
            ->where('c.cedula', 'CEDULA_OTROS_INGRESOS')
            ->orderBy('c.orden_visual')
            ->select([
                'c.id as concepto_id',
                'c.codigo_cuenta',
                'c.nombre as concepto_nombre',
                'c.rubro_ubo_id',
                'o.importe_contable as guardado_contable',
                DB::raw('COALESCE(o.ajuste_otros, 0) as ajuste_otros_ingresos'),
                DB::raw('COALESCE(o.planeacion_favor, 0) as plan_a_favor'),
            ])
            ->get()
            ->map(function ($row) use ($saldosBalanza) {
                $cta = $row->codigo_cuenta;
                $contableBalanza = 0.0;
                if ($cta && $saldosBalanza->has($cta)) {
                    $mov = $saldosBalanza->get($cta);
                    $contableBalanza = (float) $mov->abonos - (float) $mov->cargos;
                }
                // Regla especial Gaseras: 0704-0005 incluye 0704-0007 (Ingresos por Arrendamientos)
                if ($cta === '0704-0005' && $saldosBalanza->has('0704-0007')) {
                    $movArr = $saldosBalanza->get('0704-0007');
                    $contableBalanza += ((float) $movArr->abonos - (float) $movArr->cargos);
                }

                $contable = $row->guardado_contable !== null
                    ? round((float) $row->guardado_contable, 2)
                    : round($contableBalanza, 2);

                $ajuste = round((float) $row->ajuste_otros_ingresos, 2);
                $plan   = round((float) $row->plan_a_favor, 2);
                $total  = round($contable + $ajuste - $plan, 2);

                return (object) [
                    'concepto_id'           => (int) $row->concepto_id,
                    'codigo_cuenta'         => $cta,
                    'concepto_nombre'       => $row->concepto_nombre,
                    'rubro_ubo_id'          => (int) $row->rubro_ubo_id,
                    'contable'              => $contable,
                    'ajuste_otros_ingresos' => $ajuste,
                    'plan_a_favor'          => $plan,
                    'total'                 => $total,
                ];
            });

        $rubrosVarios    = $conceptosOtros->where('rubro_ubo_id', 11)->values();
        $prodFinancieros = $conceptosOtros->firstWhere('rubro_ubo_id', 10);

        $subVariosContable = round($rubrosVarios->sum('contable'), 2);
        $subVariosAjuste   = round($rubrosVarios->sum('ajuste_otros_ingresos'), 2);
        $subVariosPlan     = round($rubrosVarios->sum('plan_a_favor'), 2);
        $subVariosTotal    = round($rubrosVarios->sum('total'), 2);

        $pfContable = $prodFinancieros ? $prodFinancieros->contable : 0.0;
        $pfAjuste   = $prodFinancieros ? $prodFinancieros->ajuste_otros_ingresos : 0.0;
        $pfPlan     = $prodFinancieros ? $prodFinancieros->plan_a_favor : 0.0;
        $pfTotal    = $prodFinancieros ? $prodFinancieros->total : 0.0;

        $sumaContableOtrosCedula = round($subVariosContable + $pfContable, 2);
        $cta704 = $saldosBalanza->get('704');
        $contable704Balanza = $cta704
            ? round((float) $cta704->abonos - (float) $cta704->cargos, 2)
            : $sumaContableOtrosCedula;
        $difOtrosContable = round($sumaContableOtrosCedula - $contable704Balanza, 2);

        return [
            'unidad_operativa' => $periodo->unidadOperativa,
            'periodo'          => [
                'id'      => $periodo->id,
                'anio'    => $periodo->anio,
                'mes'     => $periodo->mes,
                'estatus' => $periodo->estatus,
            ],
            'parametros_mes' => [
                'dias_habiles'         => $diasHabiles,
                'precio_publico_c_iva' => $precioConIva,
                'precio_publico_s_iva' => $precioSinIva,
            ],
            'ventas_normales' => [
                'canales'  => $ventasNormales,
                'subtotal' => [
                    'importe_pesos' => $subNormalPesos,
                    'volumen_kg_lt' => $subNormalVol,
                    'unitario'      => $subNormalUni,
                    'calidad_vta'   => $subNormalCal,
                ],
                'cuadre_contable' => [
                    'ingreso_pago_coms_rt'          => $ingresoComsRt,
                    'desctos_bonif_804'             => $desctosBonif804,
                    'ingresos_venta_contado_0702_1' => $ingresosGasContado,
                    'ingresos_venta_credito_0702_2' => $ingresosGasCredito,
                    'diferencia_vs_contabilidad'    => $difVentasContable,
                ],
            ],
            'ventas_efe' => [
                'canales'  => $ventasEfe,
                'subtotal' => [
                    'importe_pesos' => $subEfePesos,
                    'volumen_kg_lt' => $subEfeVol,
                    'unitario'      => $subEfeUni,
                    'calidad_vta'   => $subEfeCal,
                ],
                'validacion_reporte' => [
                    'total_efe_segun_reporte' => $totalEfeSegunReporte,
                    'diferencia_vs_reporte'   => $difEfeReporte,
                    'estatus'                 => abs($difEfeReporte) < 1.0 ? 'OK' : 'ERROR',
                ],
            ],
            'ventas_intercompanias' => [
                'intercias' => [
                    'rubro_ubo_id'  => 9,
                    'es_efe'        => false,
                    'concepto'      => 'Intercias.',
                    'importe_pesos' => $interciasPesos,
                    'volumen_kg_lt' => $interciasVol,
                    'unitario'      => $interciasUni,
                    'calidad_vta'   => $interciasCal,
                ],
                'ventas_intercias_plan_favor' => $interciasPlanFav,
                'cuenta_0702_8000_contable'   => $ventasInterciasContable,
                'diferencia_vs_contabilidad'  => $difInterciasContable,
            ],
            'cuadre_volumen_operativo' => [
                'total_venta_vol'                => $totalVentaVol,
                'venta_segun_informe_diario_vol' => $ventaInformeVol,
                'diferencia_rto_vol'             => $difInformeDiarioRto,
                'diferencia_vs_efe_vol'          => $difContraVolEfe,
                'estatus'                        => abs($difContraVolEfe) < 5.0 ? 'OK' : 'ERROR',
            ],
            'otros_ingresos' => [
                'conceptos_varios' => $rubrosVarios,
                'subtotal_varios'  => [
                    'contable'              => $subVariosContable,
                    'ajuste_otros_ingresos' => $subVariosAjuste,
                    'plan_a_favor'          => $subVariosPlan,
                    'total'                 => $subVariosTotal,
                ],
                'productos_financieros' => $prodFinancieros ?? [
                    'concepto_id'           => 517,
                    'codigo_cuenta'         => '0704-0002',
                    'concepto_nombre'       => 'PRODUCTOS FINANCIEROS',
                    'rubro_ubo_id'          => 10,
                    'contable'              => $pfContable,
                    'ajuste_otros_ingresos' => $pfAjuste,
                    'plan_a_favor'          => $pfPlan,
                    'total'                 => $pfTotal,
                ],
                'cuadre_contable_704' => [
                    'suma_contable_cedula'       => $sumaContableOtrosCedula,
                    'cuenta_704_balanza'         => $contable704Balanza,
                    'diferencia_vs_contabilidad' => $difOtrosContable,
                    'estatus'                    => abs($difOtrosContable) < 1.0 ? 'OK' : 'ERROR',
                ],
            ],
        ];
    }
}
