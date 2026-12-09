<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\BalanzaMovimiento;
use Modules\Ubos\Models\CedulaGastoConciliacion;
use Modules\Ubos\Models\CedulaOtroRubro;
use Modules\Ubos\Models\PeriodoMensual;
use Modules\Ubos\Services\UboCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;

class CedulaGastosController extends Controller
{
    /**
     * Garantiza que las columnas de captura de cabecera RT existan en `periodos_mensuales`.
     */
    private function asegurarColumnasCabeceraRt(): void
    {
        try {
            $schema = Schema::connection('ubos');
            if (!$schema->hasColumn('periodos_mensuales', 'total_gastos_rt_efe')) {
                $schema->table('periodos_mensuales', function (Blueprint $table) {
                    $table->decimal('total_gastos_rt_efe', 18, 4)->default(0)->after('gastos_prorrateados_base');
                    $table->decimal('total_ingresos_rt_efe', 18, 4)->default(0)->after('total_gastos_rt_efe');
                });
            }
        } catch (\Throwable $e) {
            // Si el usuario de BD no tiene permisos DDL, se ignora silenciosamente
        }
    }

    /**
     * GET /api/ubo/periodos/cedula-gastos?unidad_operativa_id=1&anio=2026&mes=9
     * Obtiene la Cédula de Gastos de Operación (hoja C-Gastos).
     */
    public function show(Request $request): JsonResponse
    {
        $this->asegurarColumnasCabeceraRt();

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
     * PUT /api/ubo/periodos/{periodo}/cedula-gastos
     * Guarda la Cédula de Gastos (Operativos, RT Efectivo y Post-UBO) y recalcula la cascada UBO.
     */
    public function update(Request $request, PeriodoMensual $periodo, UboCalculatorService $calculator): JsonResponse
    {
        $this->asegurarColumnasCabeceraRt();

        $data = $request->validate([
            'total_gastos_rt_efe'        => 'nullable|numeric',
            'total_ingresos_rt_efe'      => 'nullable|numeric',
            'gastos'                     => 'required|array',
            'gastos.*.concepto_id'       => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'gastos.*.contable'          => 'nullable|numeric',
            'gastos.*.importe_contable'  => 'nullable|numeric',
            'gastos.*.ajuste_gastos'     => 'nullable|numeric',
            'gastos.*.conciliable_ubo'   => 'nullable|numeric',
            'gastos.*.planeacion_contra' => 'nullable|numeric',
            'gastos.*.rt'                => 'nullable|numeric',
            'gastos.*.importe_rt'        => 'nullable|numeric',
            'rt_efectivo'                => 'nullable|array',
            'rt_efectivo.*.concepto_id'  => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'rt_efectivo.*.rt'           => 'nullable|numeric',
            'rt_efectivo.*.importe_rt'   => 'nullable|numeric',
            'rt_efectivo.*.importe_neto' => 'nullable|numeric',
        ]);

        DB::connection('ubos')->transaction(function () use ($periodo, $data) {
            if (array_key_exists('total_gastos_rt_efe', $data) || array_key_exists('total_ingresos_rt_efe', $data)) {
                $camposCabecera = [];
                if (array_key_exists('total_gastos_rt_efe', $data)) {
                    $camposCabecera['total_gastos_rt_efe'] = (float) ($data['total_gastos_rt_efe'] ?? 0.0);
                }
                if (array_key_exists('total_ingresos_rt_efe', $data)) {
                    $camposCabecera['total_ingresos_rt_efe'] = (float) ($data['total_ingresos_rt_efe'] ?? 0.0);
                }
                if (!empty($camposCabecera) && Schema::connection('ubos')->hasColumn('periodos_mensuales', 'total_gastos_rt_efe')) {
                    $periodo->update($camposCabecera);
                }
            }

            $conceptosCatalogo = DB::connection('ubos')
                ->table('cat_conceptos_cedula')
                ->where('giro_id', $periodo->giro_id)
                ->get()
                ->keyBy('id');

            $saldosBalanza = BalanzaMovimiento::where('periodo_id', $periodo->id)
                ->get()
                ->keyBy('cuenta_contable');

            $existentesGastos = CedulaGastoConciliacion::where('periodo_id', $periodo->id)
                ->get()
                ->keyBy('concepto_id');

            foreach ($data['gastos'] as $g) {
                $conceptoId = (int) $g['concepto_id'];
                $cat = $conceptosCatalogo->get($conceptoId);
                if (!$cat) {
                    continue;
                }

                $valorRt = (float) ($g['rt'] ?? $g['importe_rt'] ?? 0.0);

                // Si el concepto pertenece a Egresos EFE (201..217) u Otros Ingresos EFE (251..256), se guarda en cedula_otros_rubros
                if (in_array($cat->cedula, ['CEDULA_GASTOS_RT_EGRESOS', 'CEDULA_GASTOS_RT_INGRESOS'], true)) {
                    CedulaOtroRubro::updateOrCreate(
                        ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                        [
                            'importe_contable' => 0.0,
                            'ajuste_otros'     => 0.0,
                            'planeacion_favor' => 0.0,
                            'importe_neto'     => $valorRt,
                        ]
                    );
                    continue;
                }

                $actual = $existentesGastos->get($conceptoId);
                $importeContable = $actual ? (float) $actual->importe_contable : 0.0;

                if (!$actual && $cat->codigo_cuenta && $saldosBalanza->has($cat->codigo_cuenta)) {
                    $mov = $saldosBalanza->get($cat->codigo_cuenta);
                    $importeContable = (float) $mov->cargos - (float) $mov->abonos;
                }
                if (isset($g['importe_contable']) || isset($g['contable'])) {
                    $importeContable = (float) ($g['importe_contable'] ?? $g['contable']);
                }

                CedulaGastoConciliacion::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                    [
                        'importe_contable'  => $importeContable,
                        'ajuste_gastos'     => (float) ($g['ajuste_gastos'] ?? 0.0),
                        'conciliable_ubo'   => (float) ($g['conciliable_ubo'] ?? 0.0),
                        'planeacion_contra' => (float) ($g['planeacion_contra'] ?? 0.0),
                        'importe_rt'        => $valorRt,
                    ]
                );
            }

            if (!empty($data['rt_efectivo'])) {
                foreach ($data['rt_efectivo'] as $rtItem) {
                    $conceptoId = (int) $rtItem['concepto_id'];
                    $valorNeto  = (float) ($rtItem['rt'] ?? $rtItem['importe_rt'] ?? $rtItem['importe_neto'] ?? 0.0);

                    CedulaOtroRubro::updateOrCreate(
                        ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                        [
                            'importe_contable' => 0.0,
                            'ajuste_otros'     => 0.0,
                            'planeacion_favor' => 0.0,
                            'importe_neto'     => $valorNeto,
                        ]
                    );
                }
            }
        });

        $calculator->recalcularDesdeMes($periodo->unidad_operativa_id, $periodo->anio, $periodo->mes);

        $periodoFresca = $periodo->fresh(['unidadOperativa.empresa']);

        return response()->json([
            'message'       => 'Cédula de Gastos guardada y cascada UBO recalculada correctamente.',
            'cedula_gastos' => $this->construirPayload($periodoFresca),
        ]);
    }

    /**
     * Construye la estructura completa de la hoja C-Gastos para un PeriodoMensual.
     */
    public function construirPayload(PeriodoMensual $periodo): array
    {
        $db = DB::connection('ubos');

        // 1. Traer todos los conceptos de Gastos Operativos (Rubros 18..27) y Post-UBO (Rubros 30..34)
        $renglonesGastos = $db->table('cat_conceptos_cedula as c')
            ->join('cat_rubros_ubo as r', 'r.id', '=', 'c.rubro_ubo_id')
            ->leftJoin('cedula_gastos_conciliacion as g', function ($join) use ($periodo) {
                $join->on('g.concepto_id', '=', 'c.id')
                     ->where('g.periodo_id', '=', $periodo->id);
            })
            ->leftJoin('balanza_movimientos as b', function ($join) use ($periodo) {
                $join->on('b.cuenta_contable', '=', 'c.codigo_cuenta')
                     ->where('b.periodo_id', '=', $periodo->id);
            })
            ->where('c.giro_id', $periodo->giro_id)
            ->whereIn('c.cedula', ['CEDULA_GASTOS_OPERATIVOS', 'CEDULA_GASTOS_POST_UBO'])
            ->orderBy('c.orden_visual')
            ->select([
                'c.id as concepto_id',
                'c.cedula',
                'c.codigo_cuenta',
                'c.nombre as concepto_nombre',
                'c.rubro_ubo_id',
                'c.naturaleza_contable',
                'r.clave as grupo_rubro_clave',
                'r.nombre as grupo_rubro_nombre',
                DB::raw('COALESCE(g.importe_contable, (COALESCE(b.cargos, 0) - COALESCE(b.abonos, 0)), 0) as contable'),
                DB::raw('COALESCE(g.ajuste_gastos, 0) as ajuste_gastos'),
                DB::raw('COALESCE(g.conciliable_ubo, 0) as conciliable_ubo'),
                DB::raw('COALESCE(g.planeacion_contra, 0) as planeacion_contra'),
                DB::raw('COALESCE(g.importe_rt, 0) as rt'),
            ])
            ->get()
            ->map(function ($row) {
                $row->contable          = round((float) $row->contable, 2);
                $row->ajuste_gastos     = round((float) $row->ajuste_gastos, 2);
                $row->conciliable_ubo   = round((float) $row->conciliable_ubo, 2);
                $row->planeacion_contra = round((float) $row->planeacion_contra, 2);
                $row->rt                = round((float) $row->rt, 2);
                $row->total             = round(
                    $row->contable + $row->ajuste_gastos - $row->conciliable_ubo - $row->planeacion_contra + $row->rt,
                    2
                );
                return $row;
            });

        // 2. Traer los conceptos de Egresos RT (Rubro 28) e Ingresos RT (Rubro 29)
        $renglonesRt = $db->table('cat_conceptos_cedula as c')
            ->join('cat_rubros_ubo as r', 'r.id', '=', 'c.rubro_ubo_id')
            ->leftJoin('cedula_otros_rubros as o', function ($join) use ($periodo) {
                $join->on('o.concepto_id', '=', 'c.id')
                     ->where('o.periodo_id', '=', $periodo->id);
            })
            ->where('c.giro_id', $periodo->giro_id)
            ->whereIn('c.cedula', ['CEDULA_GASTOS_RT_EGRESOS', 'CEDULA_GASTOS_RT_INGRESOS'])
            ->orderBy('c.orden_visual')
            ->select([
                'c.id as concepto_id',
                'c.cedula',
                'c.codigo_cuenta',
                'c.nombre as concepto_nombre',
                'c.rubro_ubo_id',
                'r.clave as grupo_rubro_clave',
                'r.nombre as grupo_rubro_nombre',
                DB::raw('0.0 as contable'),
                DB::raw('0.0 as ajuste_gastos'),
                DB::raw('0.0 as conciliable_ubo'),
                DB::raw('0.0 as planeacion_contra'),
                DB::raw('COALESCE(o.importe_neto, 0) as rt'),
                DB::raw('COALESCE(o.importe_neto, 0) as total'),
            ])
            ->get()
            ->map(function ($row) {
                $row->contable          = 0.0;
                $row->ajuste_gastos     = 0.0;
                $row->conciliable_ubo   = 0.0;
                $row->planeacion_contra = 0.0;
                $row->rt                = round((float) $row->rt, 2);
                $row->total             = round((float) $row->total, 2);
                return $row;
            });

        // Separar Gastos Operativos (Rubros 18..27) y agrupar con su subtotal por grupo
        $operativos = $renglonesGastos->where('cedula', 'CEDULA_GASTOS_OPERATIVOS');
        $gruposOperativos = [];
        foreach ($operativos->groupBy('rubro_ubo_id') as $rubroId => $items) {
            $first = $items->first();
            // Regla C-Gastos Excel: La cuenta 0806-0009-0001-0001 (CAS y CAE, concepto 161)
            // sí resta su Planeación en Contra en el TOTAL horizontal de su fila,
            // pero NO se suma verticalmente en el subtotal de la columna PLAN. EN CONTRA.
            $planContraGrupo = $items
                ->reject(fn ($item) => $item->codigo_cuenta === '0806-0009-0001-0001' || (int) $item->concepto_id === 161)
                ->sum('planeacion_contra');

            $gruposOperativos[] = [
                'rubro_ubo_id' => (int) $rubroId,
                'grupo_clave'  => $first->grupo_rubro_clave,
                'grupo_nombre' => strtoupper($first->grupo_rubro_nombre),
                'conceptos'    => $items->values(),
                'subtotal'     => [
                    'contable'          => round($items->sum('contable'), 2),
                    'ajuste_gastos'     => round($items->sum('ajuste_gastos'), 2),
                    'conciliable_ubo'   => round($items->sum('conciliable_ubo'), 2),
                    'planeacion_contra' => round($planContraGrupo, 2),
                    'rt'                => round($items->sum('rt'), 2),
                    'total'             => round($items->sum('total'), 2),
                ],
            ];
        }

        $egresosRt  = $renglonesRt->where('cedula', 'CEDULA_GASTOS_RT_EGRESOS')->values();
        $ingresosRt = $renglonesRt->where('cedula', 'CEDULA_GASTOS_RT_INGRESOS')->values();
        $postUbo    = $renglonesGastos->where('cedula', 'CEDULA_GASTOS_POST_UBO');

        $gruposPostUbo = [];
        foreach ($postUbo->groupBy('rubro_ubo_id') as $rubroId => $items) {
            $first = $items->first();
            $gruposPostUbo[] = [
                'rubro_ubo_id' => (int) $rubroId,
                'grupo_clave'  => $first->grupo_rubro_clave,
                'grupo_nombre' => strtoupper($first->grupo_rubro_nombre),
                'conceptos'    => $items->values(),
                'subtotal'     => [
                    'contable'          => round($items->sum('contable'), 2),
                    'ajuste_gastos'     => round($items->sum('ajuste_gastos'), 2),
                    'conciliable_ubo'   => round($items->sum('conciliable_ubo'), 2),
                    'planeacion_contra' => round($items->sum('planeacion_contra'), 2),
                    'rt'                => round($items->sum('rt'), 2),
                    'total'             => round($items->sum('total'), 2),
                ],
            ];
        }

        // 3. Cuadro superior de Validación contra Contabilidad (806 y 808 en Balanza) y Cuadre RT
        $cta806 = BalanzaMovimiento::where('periodo_id', $periodo->id)
            ->whereIn('cuenta_contable', ['806', '0806', '806.0'])
            ->orderByRaw('ABS(cargos - abonos) DESC')
            ->first();
        $cta808 = BalanzaMovimiento::where('periodo_id', $periodo->id)
            ->whereIn('cuenta_contable', ['808', '0808', '808.0'])
            ->orderByRaw('ABS(cargos - abonos) DESC')
            ->first();

        $total806Balanza = $cta806 ? round((float) $cta806->cargos - (float) $cta806->abonos, 2) : 0.0;
        $total808Balanza = $cta808 ? round((float) $cta808->cargos - (float) $cta808->abonos, 2) : 0.0;
        $sumaContableSegunCedula = round($operativos->sum('contable') + $postUbo->sum('contable'), 2);
        $difContable = round(($total806Balanza + $total808Balanza) - $sumaContableSegunCedula, 4);

        $totalRtOperativos = round($operativos->sum('rt'), 2);
        $totalEgresosEfe   = round($egresosRt->sum('rt'), 2);
        $totalIngresosEfe  = round($ingresosRt->sum('rt'), 2);

        $totalColumnaRtCedula = round($totalRtOperativos + $totalEgresosEfe + $totalIngresosEfe, 2);
        $totalGastosRtEfe     = round((float) ($periodo->total_gastos_rt_efe ?? 0.0), 2);
        $totalIngresosRtSigno = round((float) ($periodo->total_ingresos_rt_efe ?? 0.0), 2);
        $difRt                = round($totalColumnaRtCedula - $totalGastosRtEfe + $totalIngresosRtSigno, 4);

        $granTotalGastosUbo = round(
            $operativos->sum('total') + $totalEgresosEfe - $totalIngresosEfe,
            2
        );

        // En TOTAL GASTOS, la columna PLAN. EN CONTRA suma todos los grupos operativos excepto CAS y CAE (0806-0009-0001-0001)
        $totalPlanContraOperativos = round(
            $operativos
                ->reject(fn ($item) => $item->codigo_cuenta === '0806-0009-0001-0001' || (int) $item->concepto_id === 161)
                ->sum('planeacion_contra'),
            2
        );

        return [
            'unidad_operativa' => $periodo->unidadOperativa,
            'periodo'          => [
                'id'      => $periodo->id,
                'anio'    => $periodo->anio,
                'mes'     => $periodo->mes,
                'estatus' => $periodo->estatus,
            ],
            'cuadre_contable_superior' => [
                'cuenta_806_gastos_oper'    => $total806Balanza,
                'cuenta_808_gastos_financ'  => $total808Balanza,
                'total_gastos_segun_cedula' => $sumaContableSegunCedula,
                'diferencia_contable'       => $difContable,
                'estatus_contable'          => abs($difContable) < 1.0 ? 'OK' : 'ERROR',
                'total_columna_rt_cedula'   => $totalColumnaRtCedula,
                'total_gastos_rt_efe'       => $totalGastosRtEfe,
                'total_ingresos_rt_efe'     => $totalIngresosRtSigno,
                'diferencia_rt'             => $difRt,
                'estatus_rt'                => abs($difRt) < 1.0 ? 'OK' : 'ERROR',
            ],
            'grupos_gastos_operativos' => $gruposOperativos,
            'egresos_efe_rt'           => [
                'rubro_ubo_id' => 28,
                'grupo_nombre' => 'EGRESOS EFE',
                'conceptos'    => $egresosRt,
                'subtotal'     => [
                    'contable'          => 0.0,
                    'ajuste_gastos'     => 0.0,
                    'conciliable_ubo'   => 0.0,
                    'planeacion_contra' => 0.0,
                    'rt'                => $totalEgresosEfe,
                    'total'             => $totalEgresosEfe,
                ],
            ],
            'otros_ingresos_efe_rt'    => [
                'rubro_ubo_id' => 29,
                'grupo_nombre' => 'OTROS INGRESOS EFE',
                'conceptos'    => $ingresosRt,
                'subtotal'     => [
                    'contable'          => 0.0,
                    'ajuste_gastos'     => 0.0,
                    'conciliable_ubo'   => 0.0,
                    'planeacion_contra' => 0.0,
                    'rt'                => $totalIngresosEfe,
                    'total'             => $totalIngresosEfe,
                ],
            ],
            'totales_gastos_ubo'       => [
                'contable'          => round($operativos->sum('contable'), 2),
                'ajuste_gastos'     => round($operativos->sum('ajuste_gastos'), 2),
                'conciliable_ubo'   => round($operativos->sum('conciliable_ubo'), 2),
                'planeacion_contra' => $totalPlanContraOperativos,
                'rt'                => $totalColumnaRtCedula,
                'total_ubo'         => $granTotalGastosUbo,
            ],
            'gastos_despues_de_ubo'    => [
                'grupos'   => $gruposPostUbo,
                'subtotal' => [
                    'contable'          => round($postUbo->sum('contable'), 2),
                    'ajuste_gastos'     => round($postUbo->sum('ajuste_gastos'), 2),
                    'conciliable_ubo'   => round($postUbo->sum('conciliable_ubo'), 2),
                    'planeacion_contra' => round($postUbo->sum('planeacion_contra'), 2),
                    'rt'                => round($postUbo->sum('rt'), 2),
                    'total'             => round($postUbo->sum('total'), 2),
                ],
            ],
        ];
    }
}
