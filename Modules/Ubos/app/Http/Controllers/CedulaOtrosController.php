<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\BalanzaMovimiento;
use Modules\Ubos\Models\CatConceptoCedula;
use Modules\Ubos\Models\CedulaCostoInventario;
use Modules\Ubos\Models\CedulaGastoConciliacion;
use Modules\Ubos\Models\CedulaOtroRubro;
use Modules\Ubos\Models\CedulaVentaDetalle;
use Modules\Ubos\Models\PeriodoMensual;
use Modules\Ubos\Services\UboCalculatorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CedulaOtrosController extends Controller
{
/**
     * GET /api/ubo/periodos/cedula-otros?unidad_operativa_id=1&anio=2026&mes=1
     * Obtiene la Cédula para Otros Rubros (hoja C-otros: Provisión de Impuestos, Utilidad Extraordinaria,
     * Otros Ingresos por RT No UBO, Gastos Prorrateados, Ingresos/Egresos EFE, Planeación a Favor,
     * Planeación en Contra, Ajustes por Auditoría y Cascada Final U.N.O. -> Neto Contable -> Balance Dividendos).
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

        $this->asegurarConceptosAuditoria($periodo->giro_id);

        $periodo->load(['unidadOperativa.empresa']);

        return response()->json($this->construirPayload($periodo));
    }

    /**
     * PUT /api/ubo/periodos/{periodo}/cedula-otros
     * Guarda la Cédula de Otros Rubros completa y recalcula la cascada UBO desde el mes actual.
     */
    public function update(Request $request, PeriodoMensual $periodo, UboCalculatorService $calculator): JsonResponse
    {
        $data = $request->validate([
            'gastos_prorrateados_base'        => 'required|numeric',
            'total_efe_reporte_pesos'         => 'required|numeric',
            'saldo_bancos_edo_cta'            => 'nullable|numeric',
            'ajuste_favor_auditoria'          => 'nullable|numeric',
            'ajuste_contra_auditoria'         => 'nullable|numeric',

            'impuestos'                       => 'present|array',
            'impuestos.*.concepto_id'         => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'impuestos.*.contable'            => 'nullable|numeric',
            'impuestos.*.ajuste_otros'        => 'nullable|numeric',
            'impuestos.*.planeacion_favor'    => 'nullable|numeric',

            'utilidad_extraordinaria'               => 'present|array',
            'utilidad_extraordinaria.*.concepto_id' => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'utilidad_extraordinaria.*.contable'    => 'nullable|numeric',
            'utilidad_extraordinaria.*.ajuste_otros'=> 'nullable|numeric',
            'utilidad_extraordinaria.*.importe_neto'=> 'required|numeric',

            'otros_rt_no_ubo'                 => 'present|array',
            'otros_rt_no_ubo.*.concepto_id'   => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'otros_rt_no_ubo.*.importe_neto'  => 'required|numeric',

            'planeacion_favor'                => 'present|array',
            'planeacion_favor.*.concepto_id'  => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'planeacion_favor.*.importe_neto' => 'required|numeric',

            'planeacion_contra'               => 'present|array',
            'planeacion_contra.*.concepto_id' => 'required|integer|exists:ubos.cat_conceptos_cedula,id',
            'planeacion_contra.*.importe_neto'=> 'required|numeric',
        ]);

        $this->asegurarConceptosAuditoria($periodo->giro_id);

        DB::connection('ubos')->transaction(function () use ($periodo, $data) {
            // Normalizar gastos_prorrateados_base: en el Excel siempre va con signo negativo (ej. -884,159.00)
            $prorrateosBase = (float) $data['gastos_prorrateados_base'];
            if ($prorrateosBase > 0) {
                $prorrateosBase = -1.0 * $prorrateosBase;
            }

            // 1. Actualizar campos del periodo mensual (Prorrateos, Total Ingresos EFE, Saldo Bancos)
            $periodo->update([
                'gastos_prorrateados_base' => $prorrateosBase,
                'total_efe_reporte_pesos'  => (float) $data['total_efe_reporte_pesos'],
                'saldo_bancos_edo_cta'     => (float) ($data['saldo_bancos_edo_cta'] ?? $periodo->saldo_bancos_edo_cta ?? 0.0),
            ]);

            $saldosBalanza = BalanzaMovimiento::where('periodo_id', $periodo->id)
                ->whereIn('cuenta_contable', ['810', '0810', '810.0', '812', '0812', '812.0'])
                ->get()
                ->keyBy('cuenta_contable');

            $existentesOtros = CedulaOtroRubro::where('periodo_id', $periodo->id)
                ->get()
                ->keyBy('concepto_id');

            $conceptosImpuestosCat = CatConceptoCedula::where('giro_id', $periodo->giro_id)
                ->where('cedula', 'CEDULA_OTROS_IMPUESTOS')
                ->get()
                ->keyBy('id');

            // 2. Guardar Provisión de Impuestos (Rubro 35: ISR 810 y PTU 812)
            foreach ($data['impuestos'] as $imp) {
                $conceptoId = (int) $imp['concepto_id'];
                $cat = $conceptosImpuestosCat->get($conceptoId);
                if (!$cat) {
                    continue;
                }

                $actual = $existentesOtros->get($conceptoId);
                $importeContable = $actual ? (float) $actual->importe_contable : 0.0;

                if (!$actual && $cat->codigo_cuenta) {
                    $cta = $cat->codigo_cuenta;
                    $mov = $saldosBalanza->get($cta)
                        ?? $saldosBalanza->get('0' . $cta)
                        ?? $saldosBalanza->get($cta . '.0');
                    if ($mov) {
                        $importeContable = (float) $mov->cargos - (float) $mov->abonos;
                    }
                }

                if (isset($imp['contable'])) {
                    $importeContable = (float) $imp['contable'];
                }

                $ajuste    = (float) ($imp['ajuste_otros'] ?? 0.0);
                $planFavor = (float) ($imp['planeacion_favor'] ?? 0.0);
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
            }

            // 3. Guardar Utilidad Extraordinaria (Rubro 36: Conceptos 411..417)
            foreach ($data['utilidad_extraordinaria'] as $ue) {
                $conceptoId = (int) $ue['concepto_id'];
                $contable   = (float) ($ue['contable'] ?? 0.0);
                $ajuste     = (float) ($ue['ajuste_otros'] ?? 0.0);
                $neto       = (float) ($ue['importe_neto'] ?? ($contable + $ajuste));

                CedulaOtroRubro::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                    [
                        'importe_contable' => $contable,
                        'ajuste_otros'     => $ajuste,
                        'planeacion_favor' => 0.0,
                        'importe_neto'     => round($neto, 4),
                    ]
                );
            }

            // 4. Guardar Otros Ingresos por RT que NO afectan UBO (Conceptos 421..426)
            $sumaRtNoUbo = 0.0;
            foreach ($data['otros_rt_no_ubo'] as $rtNo) {
                $conceptoId = (int) $rtNo['concepto_id'];
                $neto       = round((float) ($rtNo['importe_neto'] ?? 0.0), 4);
                $sumaRtNoUbo += $neto;

                CedulaOtroRubro::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                    [
                        'importe_contable' => 0.0,
                        'ajuste_otros'     => 0.0,
                        'planeacion_favor' => 0.0,
                        'importe_neto'     => $neto,
                    ]
                );
            }

            // 5. Guardar Planeación a Favor (Rubro 40: Conceptos 431..442)
            foreach ($data['planeacion_favor'] as $pf) {
                $conceptoId = (int) $pf['concepto_id'];
                $neto       = round((float) ($pf['importe_neto'] ?? 0.0), 4);

                // Regla Excel C-otros: El renglón 437 (GASTOS PRORRATEADOS en Planeación a Favor)
                // es igual a -1 * GASTOS PRORRATEADOS BASE (ej. -(-884,159.00) = +884,159.00)
                if ($conceptoId === 437 && $neto == 0.0 && $prorrateosBase != 0.0) {
                    $neto = round(abs($prorrateosBase), 4);
                }

                CedulaOtroRubro::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                    [
                        'importe_contable' => 0.0,
                        'ajuste_otros'     => 0.0,
                        'planeacion_favor' => 0.0,
                        'importe_neto'     => $neto,
                    ]
                );
            }

            // 6. Guardar Planeación en Contra (Rubro 41: Conceptos 451..472)
            foreach ($data['planeacion_contra'] as $pc) {
                $conceptoId = (int) $pc['concepto_id'];
                $neto       = round((float) ($pc['importe_neto'] ?? 0.0), 4);

                // Si el concepto 460 (OTROS INGRESOS POR RT NO AFECTAN UBO) viene en 0 y hay captura en 421..426, sincronizarlo
                if ($conceptoId === 460 && $neto == 0.0 && $sumaRtNoUbo != 0.0) {
                    $neto = round($sumaRtNoUbo, 4);
                }

                CedulaOtroRubro::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                    [
                        'importe_contable' => 0.0,
                        'ajuste_otros'     => 0.0,
                        'planeacion_favor' => 0.0,
                        'importe_neto'     => $neto,
                    ]
                );
            }

            // 7. Guardar Ajustes de Auditoría (Rubros 42 y 43 -> Conceptos 481 y 482)
            if (array_key_exists('ajuste_favor_auditoria', $data)) {
                CedulaOtroRubro::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => 481],
                    [
                        'importe_contable' => 0.0,
                        'ajuste_otros'     => 0.0,
                        'planeacion_favor' => 0.0,
                        'importe_neto'     => round((float) ($data['ajuste_favor_auditoria'] ?? 0.0), 4),
                    ]
                );
            }

            if (array_key_exists('ajuste_contra_auditoria', $data)) {
                CedulaOtroRubro::updateOrCreate(
                    ['periodo_id' => $periodo->id, 'concepto_id' => 482],
                    [
                        'importe_contable' => 0.0,
                        'ajuste_otros'     => 0.0,
                        'planeacion_favor' => 0.0,
                        'importe_neto'     => round((float) ($data['ajuste_contra_auditoria'] ?? 0.0), 4),
                    ]
                );
            }
        });

        $calculator->recalcularDesdeMes($periodo->unidad_operativa_id, $periodo->anio, $periodo->mes);

        $periodoFresco = $periodo->fresh(['unidadOperativa.empresa']);

        return response()->json([
            'message'      => 'Cédula de Otros Rubros (C-otros) guardada y cascada UBO recalculada correctamente.',
            'cedula_otros' => $this->construirPayload($periodoFresco),
        ]);
    }

    /**
     * POST /api/ubo/periodos/{periodo}/cedula-otros/sincronizar
     * Sincroniza automáticamente en C-otros los valores espejo provenientes de C-Ingresos, C-Costos y C-Gastos,
     * y recalcula la cascada UBO.
     */
    public function sincronizarDesdeCedulas(PeriodoMensual $periodo, UboCalculatorService $calculator): JsonResponse
    {
        $this->asegurarConceptosAuditoria($periodo->giro_id);

        DB::connection('ubos')->transaction(function () use ($periodo) {
            $espejosFavor  = $this->calcularEspejosPlaneacionFavor($periodo);
            $espejosContra = $this->calcularEspejosPlaneacionContra($periodo);

            // Actualizar en Planeación a Favor los conceptos que tienen espejo desde C-Ingresos, C-Gastos o Gastos Prorrateados
            foreach ($espejosFavor as $conceptoId => $montoSugerido) {
                if ($montoSugerido != 0.0 || in_array($conceptoId, [432, 434, 436, 437, 439, 441, 442], true)) {
                    CedulaOtroRubro::updateOrCreate(
                        ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                        [
                            'importe_contable' => 0.0,
                            'ajuste_otros'     => 0.0,
                            'planeacion_favor' => 0.0,
                            'importe_neto'     => round($montoSugerido, 4),
                        ]
                    );
                }
            }

            // En Planeación en Contra, si el usuario ya desglosó manualmente Sueldos (456) y Sueldo Subdirección (457)
            // y su suma coincide con el espejo de Gastos Personal, preservar su separación 456 vs 457
            $existentesContra = CedulaOtroRubro::where('periodo_id', $periodo->id)
                ->whereIn('concepto_id', [456, 457])
                ->get()
                ->keyBy('concepto_id');
            $actual456 = isset($existentesContra[456]) ? (float) $existentesContra[456]->importe_neto : 0.0;
            $actual457 = isset($existentesContra[457]) ? (float) $existentesContra[457]->importe_neto : 0.0;
            $espejoPersonal = $espejosContra[456] ?? 0.0;

            foreach ($espejosContra as $conceptoId => $montoSugerido) {
                if ($conceptoId === 456 && $actual457 != 0.0 && abs(($actual456 + $actual457) - $espejoPersonal) < 2.0) {
                    continue;
                }
                if ($conceptoId === 457 && $actual457 != 0.0) {
                    continue;
                }
                if ($montoSugerido != 0.0) {
                    CedulaOtroRubro::updateOrCreate(
                        ['periodo_id' => $periodo->id, 'concepto_id' => $conceptoId],
                        [
                            'importe_contable' => 0.0,
                            'ajuste_otros'     => 0.0,
                            'planeacion_favor' => 0.0,
                            'importe_neto'     => round($montoSugerido, 4),
                        ]
                    );
                }
            }

            // Sincronizar también Total Ingresos EFE con el reporte/subtotal de C-Ingresos si aún está en 0
            $ventasEfePesos = (float) CedulaVentaDetalle::where('periodo_id', $periodo->id)
                ->where('es_efe', true)
                ->sum('importe_pesos');
            $efeRef = $periodo->total_efe_reporte_validacion != 0
                ? (float) $periodo->total_efe_reporte_validacion
                : $ventasEfePesos;

            if ($periodo->total_efe_reporte_pesos == 0 && $efeRef != 0) {
                $periodo->update(['total_efe_reporte_pesos' => $efeRef]);
            }
        });

        $calculator->recalcularDesdeMes($periodo->unidad_operativa_id, $periodo->anio, $periodo->mes);

        $periodoFresco = $periodo->fresh(['unidadOperativa.empresa']);

        return response()->json([
            'message'      => 'Valores espejo de C-Ingresos, C-Costos y C-Gastos sincronizados en C-otros correctamente.',
            'cedula_otros' => $this->construirPayload($periodoFresco),
        ]);
    }

    /**
     * Asegura que existan los conceptos 481 (Rubro 42: Ajustes a Favor x Auditoría)
     * y 482 (Rubro 43: Ajustes en Contra x Auditoría) en `cat_conceptos_cedula`.
     */
    private function asegurarConceptosAuditoria(int $giroId = 1): void
    {
        CatConceptoCedula::firstOrCreate(
            ['id' => 481],
            [
                'giro_id'             => $giroId,
                'cedula'              => 'CEDULA_OTROS_UT_EXTRA',
                'codigo_cuenta'       => null,
                'nombre'              => 'AJUSTES A FAVOR X AUDITORIA',
                'rubro_ubo_id'        => 42,
                'naturaleza_contable' => 'MANUAL',
                'orden_visual'        => 910,
            ]
        );

        CatConceptoCedula::firstOrCreate(
            ['id' => 482],
            [
                'giro_id'             => $giroId,
                'cedula'              => 'CEDULA_OTROS_UT_EXTRA',
                'codigo_cuenta'       => null,
                'nombre'              => 'AJUSTES EN CONTRA X AUDITORIA',
                'rubro_ubo_id'        => 43,
                'naturaleza_contable' => 'MANUAL',
                'orden_visual'        => 920,
            ]
        );
    }

    /**
     * Construye el payload completo de la hoja C-otros validado al 100% contra el Excel.
     */
    public function construirPayload(PeriodoMensual $periodo): array
    {
        $db = DB::connection('ubos');

        $saldosBalanza = BalanzaMovimiento::where('periodo_id', $periodo->id)
            ->whereIn('cuenta_contable', [
                '702', '0702', '702.0', '0702-0001', '0702-0002', '0702-8000',
                '704', '0704', '704.0',
                '706', '0706', '706.0',
                '802', '0802', '802.0', '0802-0001',
                '804', '0804', '804.0',
                '806', '0806', '806.0',
                '808', '0808', '808.0',
                '810', '0810', '810.0',
                '812', '0812', '812.0',
            ])
            ->get()
            ->keyBy('cuenta_contable');

        $otrosGuardados = CedulaOtroRubro::where('periodo_id', $periodo->id)
            ->get()
            ->keyBy('concepto_id');

        // =========================================================================
        // 1. PROVISIÓN DE IMPUESTOS (Rubro 35: ISR 810 y PTU 812)
        // =========================================================================
        $catImpuestos = $db->table('cat_conceptos_cedula')
            ->where('giro_id', $periodo->giro_id)
            ->where('cedula', 'CEDULA_OTROS_IMPUESTOS')
            ->orderBy('orden_visual')
            ->get();

        $renglonesImpuestos = [];
        $subImpContable     = 0.0;
        $subImpAjuste       = 0.0;
        $subImpPlanFavor    = 0.0;
        $subImpTotal        = 0.0;
        $sumaBalanza810_812 = 0.0;

        foreach ($catImpuestos as $c) {
            $cta = (string) $c->codigo_cuenta;
            $mov = $saldosBalanza->get($cta)
                ?? $saldosBalanza->get('0' . $cta)
                ?? $saldosBalanza->get($cta . '.0');

            $contableBalanza = $mov ? round((float) $mov->cargos - (float) $mov->abonos, 2) : 0.0;
            $sumaBalanza810_812 += $contableBalanza;

            $reg = $otrosGuardados->get($c->id);
            $contable  = $reg ? round((float) $reg->importe_contable, 2) : $contableBalanza;
            if ($contable == 0.0 && $contableBalanza != 0.0 && (!$reg || $reg->importe_neto == 0.0)) {
                $contable = $contableBalanza;
            }
            $ajuste    = $reg ? round((float) $reg->ajuste_otros, 2) : 0.0;
            $planFavor = $reg ? round((float) $reg->planeacion_favor, 2) : 0.0;
            $total     = round($contable + $ajuste - $planFavor, 2);

            $subImpContable  += $contable;
            $subImpAjuste    += $ajuste;
            $subImpPlanFavor += $planFavor;
            $subImpTotal     += $total;

            $renglonesImpuestos[] = [
                'concepto_id'      => (int) $c->id,
                'codigo_cuenta'    => $cta,
                'concepto_nombre'  => $c->nombre,
                'rubro_ubo_id'     => (int) $c->rubro_ubo_id,
                'contable'         => $contable,
                'ajuste_otros'     => $ajuste,
                'planeacion_favor' => $planFavor,
                'importe_neto'     => $total,
            ];
        }

        $subImpContable     = round($subImpContable, 2);
        $subImpAjuste       = round($subImpAjuste, 2);
        $subImpPlanFavor    = round($subImpPlanFavor, 2);
        $subImpTotal        = round($subImpTotal, 2);
        $sumaBalanza810_812 = round($sumaBalanza810_812, 2);
        $difImpContable     = round($subImpContable - $sumaBalanza810_812, 2);

        // =========================================================================
        // 2. UTILIDAD EXTRAORDINARIA (Rubro 36: Conceptos 411..417)
        // =========================================================================
        $catUtExtra = $db->table('cat_conceptos_cedula')
            ->where('giro_id', $periodo->giro_id)
            ->where('cedula', 'CEDULA_OTROS_UT_EXTRA')
            ->where('rubro_ubo_id', 36)
            ->orderBy('orden_visual')
            ->get();

        $renglonesUtExtra = [];
        $subUtExtraTotal  = 0.0;

        foreach ($catUtExtra as $c) {
            $reg  = $otrosGuardados->get($c->id);
            $neto = $reg ? round((float) $reg->importe_neto, 2) : 0.0;
            $subUtExtraTotal += $neto;

            $renglonesUtExtra[] = [
                'concepto_id'     => (int) $c->id,
                'concepto_nombre' => $c->nombre,
                'rubro_ubo_id'    => 36,
                'importe_neto'    => $neto,
            ];
        }
        $subUtExtraTotal = round($subUtExtraTotal, 2);

        // =========================================================================
        // 3. OTROS INGRESOS POR RT (NO AFECTAN UBO) (Conceptos 421..426)
        // =========================================================================
        $catRtNoUbo = $db->table('cat_conceptos_cedula')
            ->where('giro_id', $periodo->giro_id)
            ->where('cedula', 'CEDULA_OTROS_RT_NO_UBO')
            ->orderBy('orden_visual')
            ->get();

        $renglonesRtNoUbo = [];
        $subRtNoUboTotal  = 0.0;

        foreach ($catRtNoUbo as $c) {
            $reg  = $otrosGuardados->get($c->id);
            $neto = $reg ? round((float) $reg->importe_neto, 2) : 0.0;
            $subRtNoUboTotal += $neto;

            $renglonesRtNoUbo[] = [
                'concepto_id'     => (int) $c->id,
                'concepto_nombre' => $c->nombre,
                'importe_neto'    => $neto,
            ];
        }
        $subRtNoUboTotal = round($subRtNoUboTotal, 2);

        // =========================================================================
        // 4. GASTOS PRORRATEADOS (Rubro 37 UBO)
        // Regla Excel Gaseras:
        // - En C-otros se captura el Gasto Prorrateado Base en negativo (ej. -884,159.00 en Ene; -955,355.00 en Sep).
        // - Ese mismo monto con signo positivo (+884,159.00 / +955,355.00) pasa al concepto 437 de Planeación a Favor.
        // - Y en la Base de Datos Mensual (Rubro 37) = Gastos Prorrateados Base - Conciliable UBO de CAS y CAE.
        // =========================================================================
        $gastoCasCae = CedulaGastoConciliacion::where('periodo_id', $periodo->id)
            ->where('concepto_id', 161)
            ->first();
        $conciliableCasCae = $gastoCasCae ? round((float) $gastoCasCae->conciliable_ubo, 2) : 0.0;
        $gastosProrrateadosBase = round((float) $periodo->gastos_prorrateados_base, 2);
        $totalGastosProrrateadosRubro37 = round($gastosProrrateadosBase - $conciliableCasCae, 2);

        // =========================================================================
        // 5. CONCILIACIÓN E.F.E. (Rubros 38, 39 y 109 EFE Neto)
        // =========================================================================
        $ventasEfeSubtotal = round((float) CedulaVentaDetalle::where('periodo_id', $periodo->id)
            ->where('es_efe', true)
            ->sum('importe_pesos'), 2);
        $efeReporteValidacion = round((float) ($periodo->total_efe_reporte_validacion != 0
            ? $periodo->total_efe_reporte_validacion
            : $ventasEfeSubtotal), 2);

        $totalIngresosEfe38 = round((float) ($periodo->total_efe_reporte_pesos != 0
            ? $periodo->total_efe_reporte_pesos
            : $efeReporteValidacion), 2);

        // RT de Sueldos (Grupo 18 en C-Gastos) + Egresos EFE (Rubro 28 en C-Gastos)
        $rtSueldos18 = round((float) $db->table('cedula_gastos_conciliacion as g')
            ->join('cat_conceptos_cedula as c', 'c.id', '=', 'g.concepto_id')
            ->where('g.periodo_id', $periodo->id)
            ->where('c.rubro_ubo_id', 18)
            ->sum('g.importe_rt'), 2);

        $egresosEfe28 = round((float) $db->table('cedula_otros_rubros as o')
            ->join('cat_conceptos_cedula as c', 'c.id', '=', 'o.concepto_id')
            ->where('o.periodo_id', $periodo->id)
            ->where('c.rubro_ubo_id', 28)
            ->sum('o.importe_neto'), 2);

        $totalEgresosEfe39 = round($rtSueldos18 + $egresosEfe28, 2);
        $efeNeto109        = round($totalIngresosEfe38 - $totalEgresosEfe39, 2);
        $difIngresosEfeVsReporte = round($totalIngresosEfe38 - $efeReporteValidacion, 2);

        // =========================================================================
        // 6. PLANEACIÓN A FAVOR (Rubro 40: Conceptos 431..442)
        // =========================================================================
        $espejosFavor = $this->calcularEspejosPlaneacionFavor($periodo);
        $catPlanFavor = $db->table('cat_conceptos_cedula')
            ->where('giro_id', $periodo->giro_id)
            ->where('cedula', 'CEDULA_OTROS_PLAN_FAVOR')
            ->orderBy('orden_visual')
            ->get();

        $renglonesPlanFavor = [];
        $subPlanFavorTotal  = 0.0;

        foreach ($catPlanFavor as $c) {
            $cid      = (int) $c->id;
            $reg      = $otrosGuardados->get($cid);
            $sugerido = round($espejosFavor[$cid] ?? 0.0, 2);
            $neto     = $reg ? round((float) $reg->importe_neto, 2) : $sugerido;

            // Si el registro estaba en 0 pero hay espejo directo (ej. 437 Gastos Prorrateados o 434 Otros Ingresos), mostrar el sugerido
            if ($neto == 0.0 && $sugerido != 0.0 && (!$reg || $reg->importe_neto == 0.0)) {
                $neto = $sugerido;
            }

            $subPlanFavorTotal += $neto;

            $renglonesPlanFavor[] = [
                'concepto_id'       => $cid,
                'concepto_nombre'   => $c->nombre,
                'rubro_ubo_id'      => 40,
                'sugerido_cedulas'  => $sugerido,
                'importe_neto'      => $neto,
                'origen_espejo'     => $this->etiquetaOrigenPlanFavor($cid),
            ];
        }
        $subPlanFavorTotal = round($subPlanFavorTotal, 2);

        // Total Planeación a Favor esperado según C-Ingresos + Gastos Prorrateados + C-Gastos (partidas negativas en Plan en Contra)
        $planFavorOtrosIngresosCedula = round((float) $db->table('cedula_otros_rubros as o')
            ->join('cat_conceptos_cedula as c', 'c.id', '=', 'o.concepto_id')
            ->where('o.periodo_id', $periodo->id)
            ->where('c.cedula', 'CEDULA_OTROS_INGRESOS')
            ->sum('o.planeacion_favor'), 2);
        $planFavorInterciasCedula = round((float) ($periodo->ventas_intercias_plan_favor ?? 0.0), 2);
        $totalPlanFavorEsperado   = round(array_sum($espejosFavor), 2);
        $difPlanFavorVsCIngresos  = round($subPlanFavorTotal - $totalPlanFavorEsperado, 2);

        // =========================================================================
        // 7. PLANEACIÓN EN CONTRA (Rubro 41: Conceptos 451..472)
        // =========================================================================
        $espejosContra = $this->calcularEspejosPlaneacionContra($periodo);
        $catPlanContra = $db->table('cat_conceptos_cedula')
            ->where('giro_id', $periodo->giro_id)
            ->where('cedula', 'CEDULA_OTROS_PLAN_CONTRA')
            ->orderBy('orden_visual')
            ->get();

        // Verificar si Sueldo Subdirección (457) ya tiene captura manual para descontarlo del sugerido de 456 (Sueldos)
        $guardado457 = isset($otrosGuardados[457]) ? round((float) $otrosGuardados[457]->importe_neto, 2) : 0.0;
        if ($guardado457 > 0 && ($espejosContra[456] ?? 0) > $guardado457) {
            $espejosContra[456] = round($espejosContra[456] - $guardado457, 2);
            $espejosContra[457] = $guardado457;
        }

        $renglonesPlanContra = [];
        $subPlanContraTotal  = 0.0;

        foreach ($catPlanContra as $c) {
            $cid      = (int) $c->id;
            $reg      = $otrosGuardados->get($cid);
            $sugerido = round($espejosContra[$cid] ?? 0.0, 2);
            $neto     = $reg ? round((float) $reg->importe_neto, 2) : 0.0;

            if ((!$reg || $neto == 0.0) && $sugerido != 0.0) {
                $neto = $sugerido;
            }

            $subPlanContraTotal += $neto;

            $renglonesPlanContra[] = [
                'concepto_id'      => $cid,
                'concepto_nombre'  => $c->nombre,
                'rubro_ubo_id'     => 41,
                'sugerido_cedulas' => $sugerido,
                'importe_neto'     => $neto,
                'origen_espejo'    => $this->etiquetaOrigenPlanContra($cid),
            ];
        }
        $subPlanContraTotal = round($subPlanContraTotal, 2);

        // Cuadre contra C-Gastos (Columna Planeación en Contra) + C-Costos (Plan en Contra Compras) + RT No UBO
        $costoInv = CedulaCostoInventario::find($periodo->id);
        $planContraComprasCosto = $costoInv ? round((float) $costoInv->plan_en_contra_pesos, 2) : 0.0;
        $planContraGastosTotal  = round(array_sum($espejosContra) - $planContraComprasCosto - $subRtNoUboTotal, 2);
        $totalPlanContraSegunCedulas = round(array_sum($espejosContra), 2);
        $difPlanContraVsCedulas      = round($subPlanContraTotal - $totalPlanContraSegunCedulas, 2);

        // =========================================================================
        // 8. AUDITORÍA, BANCOS Y CASCADA DE CIERRE (DE U.B.O. NETO A RES. TOT BAL. DIV.)
        // =========================================================================
        $regAudFavor  = $otrosGuardados->get(481);
        $regAudContra = $otrosGuardados->get(482);
        $ajusteFavorAuditoria  = $regAudFavor ? round((float) $regAudFavor->importe_neto, 2) : 0.0;
        $ajusteContraAuditoria = $regAudContra ? round((float) $regAudContra->importe_neto, 2) : 0.0;
        $saldoBancosEdoCta     = round((float) ($periodo->saldo_bancos_edo_cta ?? 0.0), 2);

        // Obtener U.B.O. (106) y U.B.O. NETO (107) actuales del snapshot del periodo
        $snapsCascada = $db->table('ubo_snapshot_mensual')
            ->where('periodo_id', $periodo->id)
            ->whereIn('rubro_id', [101, 104, 105, 106, 107])
            ->pluck('mes_pesos', 'rubro_id');

        $ubo106     = round((float) ($snapsCascada[106] ?? 0.0), 2);
        $uboNeto107 = round((float) ($snapsCascada[107] ?? 0.0), 2);

        // Fórmulas exactas de la cascada final (Secciones 8, 9 y 10 del Excel UBO)
        // 108: U.N.O. = U.B.O. NETO (107) - Impuestos (35) + Ut. Extraordinaria (36) + Gastos Prorrateados (37)
        $uno108 = round($uboNeto107 - $subImpTotal + $subUtExtraTotal + $totalGastosProrrateadosRubro37, 2);

        // 110: RT Neto = EFE Neto (109) - Planeación a Favor (40) + Planeación en Contra (41)
        $rtNeto110 = round($efeNeto109 - $subPlanFavorTotal + $subPlanContraTotal, 2);

        // 111: Neto Contable = U.N.O. (108) - RT Neto (110)
        $netoContable111 = round($uno108 - $rtNeto110, 2);

        // 112: RESULTADO PRE BAL. DIV. = Neto Contable (111) + Ajustes Favor Aud (42) - Ajustes Contra Aud (43)
        $resPreBalDiv112 = round($netoContable111 + $ajusteFavorAuditoria - $ajusteContraAuditoria, 2);

        // 113: RESULTADO REV BAL. DIV. = RT Neto (110)
        $resRevBalDiv113 = $rtNeto110;

        // 114: RESULTADO TOT BAL. DIV. = RESULTADO PRE BAL. DIV. (112) + RESULTADO REV BAL. DIV. (113)
        $resTotBalDiv114 = round($resPreBalDiv112 + $resRevBalDiv113, 2);

        // Calcular Utilidad Neta Contable del Estado de Resultados desde la Balanza (702 + 704 + 706 - 802 - 804 - 806 - 808 - 810 - 812)
        $utilidadNetaEdoResultados = $this->calcularUtilidadNetaEstadoResultados($saldosBalanza, $subImpTotal);
        $difNetoContableVsEdoRes   = $utilidadNetaEdoResultados !== null
            ? round($netoContable111 - $utilidadNetaEdoResultados, 2)
            : 0.0;

        return [
            'unidad_operativa' => $periodo->unidadOperativa,
            'periodo'          => [
                'id'      => $periodo->id,
                'anio'    => $periodo->anio,
                'mes'     => $periodo->mes,
                'estatus' => $periodo->estatus,
            ],
            'impuestos' => [
                'rubro_ubo_id' => 35,
                'grupo_nombre' => 'PROVISIÓN DE IMPUESTOS (ISR Y PTU)',
                'conceptos'    => $renglonesImpuestos,
                'subtotal'     => [
                    'contable'         => $subImpContable,
                    'ajuste_otros'     => $subImpAjuste,
                    'planeacion_favor' => $subImpPlanFavor,
                    'importe_neto'     => $subImpTotal,
                ],
                'cuadre_contable' => [
                    'suma_contable_cedula'       => $subImpContable,
                    'cuentas_810_812_balanza'    => $sumaBalanza810_812,
                    'diferencia_vs_contabilidad' => $difImpContable,
                    'estatus'                    => abs($difImpContable) < 1.0 ? 'OK' : 'ERROR',
                ],
            ],
            'utilidad_extraordinaria' => [
                'rubro_ubo_id' => 36,
                'grupo_nombre' => 'UTILIDAD EXTRAORDINARIA',
                'conceptos'    => $renglonesUtExtra,
                'subtotal'     => [
                    'importe_neto' => $subUtExtraTotal,
                ],
            ],
            'otros_ingresos_rt_no_ubo' => [
                'grupo_nombre'       => 'OTROS INGRESOS POR RT (NO AFECTAN UBO)',
                'concepto_espejo_id' => 460,
                'conceptos'          => $renglonesRtNoUbo,
                'subtotal'           => [
                    'importe_neto' => $subRtNoUboTotal,
                ],
            ],
            'gastos_prorrateados' => [
                'rubro_ubo_id'              => 37,
                'gastos_prorrateados_base'  => $gastosProrrateadosBase,
                'conciliable_ubo_cas_cae'   => $conciliableCasCae,
                'total_gastos_prorrateados' => $totalGastosProrrateadosRubro37,
                'formula_texto'             => 'Gastos Prorrateados Base (C-otros) - Conciliable en UBO de CAS y CAE (C-Gastos Cta 0806-0009-0001-0001)',
            ],
            'conciliacion_efe' => [
                'total_ingresos_efe_rubro_38' => $totalIngresosEfe38,
                'ventas_efe_c_ingresos'       => $ventasEfeSubtotal,
                'reporte_efe_c_ingresos'      => $efeReporteValidacion,
                'diferencia_ingresos_efe'     => $difIngresosEfeVsReporte,
                'estatus_ingresos_efe'        => abs($difIngresosEfeVsReporte) < 1.0 ? 'OK' : 'ERROR',
                'rt_sueldos_c_gastos'         => $rtSueldos18,
                'egresos_efe_rubro_28'        => $egresosEfe28,
                'total_egresos_efe_rubro_39'  => $totalEgresosEfe39,
                'efe_neto_rubro_109'          => $efeNeto109,
            ],
            'planeacion_favor' => [
                'rubro_ubo_id' => 40,
                'grupo_nombre' => 'PLANEACIÓN A FAVOR',
                'conceptos'    => $renglonesPlanFavor,
                'subtotal'     => [
                    'sugerido_cedulas' => $totalPlanFavorEsperado,
                    'importe_neto'     => $subPlanFavorTotal,
                ],
                'validacion_c_ingresos' => [
                    'plan_favor_otros_ingresos_0704' => $planFavorOtrosIngresosCedula,
                    'plan_favor_ventas_intercias'    => $planFavorInterciasCedula,
                    'total_plan_favor_c_ingresos'    => $totalPlanFavorEsperado,
                    'diferencia'                     => $difPlanFavorVsCIngresos,
                    'estatus'                        => abs($difPlanFavorVsCIngresos) < 2.0 ? 'OK' : 'ERROR',
                ],
            ],
            'planeacion_contra' => [
                'rubro_ubo_id' => 41,
                'grupo_nombre' => 'PLANEACIÓN EN CONTRA',
                'conceptos'    => $renglonesPlanContra,
                'subtotal'     => [
                    'sugerido_cedulas' => $totalPlanContraSegunCedulas,
                    'importe_neto'     => $subPlanContraTotal,
                ],
                'validacion_cedulas' => [
                    'plan_contra_compras_c_costo' => $planContraComprasCosto,
                    'plan_contra_gastos_c_gastos' => $planContraGastosTotal,
                    'otros_ingresos_rt_no_ubo'    => $subRtNoUboTotal,
                    'total_segun_cedulas'         => $totalPlanContraSegunCedulas,
                    'diferencia'                  => $difPlanContraVsCedulas,
                    'estatus'                     => abs($difPlanContraVsCedulas) < 2.0 ? 'OK' : 'ERROR',
                ],
            ],
            'auditoria_y_bancos' => [
                'ajuste_favor_auditoria_rubro_42'  => $ajusteFavorAuditoria,
                'ajuste_contra_auditoria_rubro_43' => $ajusteContraAuditoria,
                'saldo_bancos_edo_cta'             => $saldoBancosEdoCta,
            ],
            'resumen_cascada_final' => [
                'ubo_106'                        => $ubo106,
                'ubo_neto_107'                   => $uboNeto107,
                'impuestos_35'                   => $subImpTotal,
                'utilidad_extra_36'              => $subUtExtraTotal,
                'gastos_prorrateados_37'         => $totalGastosProrrateadosRubro37,
                'uno_108'                        => $uno108,
                'total_ingresos_efe_38'          => $totalIngresosEfe38,
                'total_egresos_efe_39'           => $totalEgresosEfe39,
                'efe_neto_109'                   => $efeNeto109,
                'planeacion_favor_40'            => $subPlanFavorTotal,
                'planeacion_contra_41'           => $subPlanContraTotal,
                'rt_neto_110'                    => $rtNeto110,
                'neto_contable_111'              => $netoContable111,
                'utilidad_neta_edo_resultados'   => $utilidadNetaEdoResultados,
                'diferencia_vs_edo_resultados'   => $difNetoContableVsEdoRes,
                'estatus_vs_edo_resultados'      => abs($difNetoContableVsEdoRes) < 5.0 ? 'OK' : 'ERROR',
                'ajuste_favor_aud_42'            => $ajusteFavorAuditoria,
                'ajuste_contra_aud_43'           => $ajusteContraAuditoria,
                'res_pre_bal_div_112'            => $resPreBalDiv112,
                'res_rev_bal_div_113'            => $resRevBalDiv113,
                'res_tot_bal_div_114'            => $resTotBalDiv114,
            ],
        ];
    }

    /**
     * Calcula los importes espejo de Planeación a Favor (Conceptos 431..442)
     * exactamente con las reglas de la hoja `CEDULA PARA OTROS RUBROS` del Excel:
     * - 432 VENTAS DE ACTIVO <- C-Ingresos 0704-0003 (512) col. PLAN A FAVOR
     * - 434 OTROS INGRESOS <- C-Ingresos 0704-0005 (514) col. PLAN A FAVOR ($30,000.00 mensuales) + Ventas Intercias Plan a Favor
     * - 435 REMANENTE PTU <- C-Otros 812 (402) col. PLAN A FAVOR
     * - 436 IMPUESTOS MUNICIPALES Y ESTATALES <- Si 0806-0009-0003-0002 (137) en C-Gastos tiene PLAN EN CONTRA negativo (ej. -31,020.00 en Ene -> +31,020.00)
     * - 437 GASTOS PRORRATEADOS <- -1 * GASTOS PRORRATEADOS BASE (ej. -(-884,159.00) = +884,159.00 en Ene; +955,355.00 en Sep)
     * - 439 HONORARIOS <- De 0806-0009-0001-0002 (128) en C-Gastos cuando tiene PLAN EN CONTRA negativo (ej. -5,192.16 -> +5,192.16)
     * - 441 CASTIGOS DE CUENTAS <- C-Ingresos 0704-0004 (513) col. PLAN A FAVOR
     * - 442 INTERESES <- C-Ingresos 0704-0002 (517) col. PLAN A FAVOR
     *
     * @return array<int, float>
     */
    private function calcularEspejosPlaneacionFavor(PeriodoMensual $periodo): array
    {
        $otros = CedulaOtroRubro::where('periodo_id', $periodo->id)
            ->whereIn('concepto_id', [401, 402, 439, 469, 511, 512, 513, 514, 515, 516, 517])
            ->get()
            ->keyBy('concepto_id');

        $pf = fn (int $cid): float => isset($otros[$cid]) ? (float) $otros[$cid]->planeacion_favor : 0.0;

        $gastos = CedulaGastoConciliacion::where('periodo_id', $periodo->id)
            ->whereIn('concepto_id', [128, 129, 137])
            ->get()
            ->keyBy('concepto_id');

        // 436: Impuestos Municipales y Estatales (cuando en C-Gastos concepto 137 la col. Plan en Contra es negativa, ej. -31,020.00 en Enero)
        $plan137 = isset($gastos[137]) ? (float) $gastos[137]->planeacion_contra : 0.0;
        $impuestosMunFavor = $plan137 < 0.0 ? abs($plan137) : 0.0;

        // 437: Gastos Prorrateados = abs(gastos_prorrateados_base) (ej. 884,159.00 en Ene, 955,355.00 en Sep)
        $prorrateosFavor = $periodo->gastos_prorrateados_base != 0.0
            ? abs((float) $periodo->gastos_prorrateados_base)
            : 0.0;

        // 439: Honorarios (en C-Gastos concepto 128: si es negativo p.ej. -5,192.16 pasa como +5,192.16;
        // y si en el mismo mes hubo Honorarios Abogados en 469 como en Jul/Sep, la diferencia 469 - 128 es 5,192.16)
        $plan128 = isset($gastos[128]) ? (float) $gastos[128]->planeacion_contra : 0.0;
        $guardado439 = isset($otros[439]) ? (float) $otros[439]->importe_neto : 0.0;
        if ($plan128 < 0.0) {
            $honorariosFavor = abs($plan128);
        } elseif ($guardado439 > 0.0) {
            $honorariosFavor = $guardado439;
        } else {
            $honorariosFavor = 0.0;
        }

        return [
            431 => 0.0,
            432 => round($pf(512), 4),
            433 => 0.0,
            434 => round($pf(511) + $pf(514) + $pf(515) + $pf(516) + (float) ($periodo->ventas_intercias_plan_favor ?? 0.0), 4),
            435 => round($pf(402), 4),
            436 => round($impuestosMunFavor, 4),
            437 => round($prorrateosFavor, 4),
            438 => 0.0,
            439 => round($honorariosFavor, 4),
            440 => 0.0,
            441 => round($pf(513), 4),
            442 => round($pf(517), 4),
        ];
    }

    /**
     * Calcula los importes espejo de Planeación en Contra (Conceptos 451..472)
     * exactamente con las reglas de la hoja `CEDULA PARA OTROS RUBROS` del Excel:
     * - 451 COMPRAS GAS L.P. <- C-Costos `plan_en_contra_pesos`
     * - 453 GASTOS DE VIAJES SOCIOS <- C-Gastos `150` (`0806-0006-0004`)
     * - 454 UNIFORMES <- C-Gastos `105` (`0806-0001-0005`)
     * - 455 HONORARIOS CORPORATIVOS <- C-Gastos `161` (`0806-0009-0001-0001 CAS y CAE`)
     * - 456 SUELDOS (+ 457 SUELDO SUBDIRECCION) <- C-Gastos `101..104, 106..113` (Grupo Personal)
     * - 458 ATENCION CLIENTES <- C-Gastos `147` (`0806-0006-0001`)
     * - 460 OTROS INGRESOS POR RT (NO AFECTAN UBO) <- Suma de `421..426`
     * - 461 MTTO PLANTA <- C-Gastos `119..125, 310, 313, 314`
     * - 462 MTTO DE VEHICULOS <- C-Gastos `114..115, 311, 312`
     * - 463 SEGUROS Y FIANZAS, TEN <- C-Gastos `126` (`0806-0009-0002 SEGUROS y FIANZAS`)
     * - 464 IMPUESTOS MUNICIPALES ESTATALES <- C-Gastos `137` (`0806-0009-0003-0002`, cuando > 0)
     * - 465 SERVICIOS DIVERSOS <- C-Gastos `142` (`0806-0009-0010 SERVICIOS DIVERSOS`)
     * - 466 CUOTAS Y SUSCRIPCIONES <- C-Gastos `136` (`0806-0009-0007`)
     * - 467 IMPUESTOS VEHICULOS <- C-Gastos `127` (`0806-0009-0003-0001 TENENCIAS`, ej. 280,695.50 en Mar)
     * - 469 HONORARIOS ABOGADOS <- C-Gastos `128, 129` (cuando > 0, más el espejo 439 si fue neteado en 128 como en Jul y Sep)
     * - 470 TELEFONIA Y ENLACES <- C-Gastos `148` (`0806-0006-0002`)
     * - 471 OTROS HONORARIOS <- C-Gastos `130, 131, 132, 143`
     * - 472 GASTOS POR FLETES <- C-Gastos `135, 141`
     *
     * @return array<int, float>
     */
    private function calcularEspejosPlaneacionContra(PeriodoMensual $periodo): array
    {
        $costo = CedulaCostoInventario::find($periodo->id);
        $planContraCompras = $costo ? (float) $costo->plan_en_contra_pesos : 0.0;

        $gastos = CedulaGastoConciliacion::where('periodo_id', $periodo->id)
            ->get()
            ->keyBy('concepto_id');

        $sumGastos = function (array $conceptoIds) use ($gastos): float {
            $total = 0.0;
            foreach ($conceptoIds as $id) {
                if (isset($gastos[$id])) {
                    $total += (float) $gastos[$id]->planeacion_contra;
                }
            }
            return round($total, 4);
        };

        $sumaRtNoUbo = (float) CedulaOtroRubro::where('periodo_id', $periodo->id)
            ->whereBetween('concepto_id', [421, 426])
            ->sum('importe_neto');

        // 137: Impuestos Estatales y Municipales (solo si es positivo va en Contra #464; si es negativo va a Favor #436)
        $plan137 = $sumGastos([137]);
        $impuestosMunContra = $plan137 > 0.0 ? $plan137 : 0.0;

        // 128 + 129: Honorarios Abogados (si 128 > 0 en C-Gastos, en el Excel es 469 Honorarios Abogados menos 439 Honorarios a Favor)
        $plan128 = $sumGastos([128]);
        $plan129 = $sumGastos([129]);
        $guardado439 = (float) (CedulaOtroRubro::where('periodo_id', $periodo->id)
            ->where('concepto_id', 439)
            ->value('importe_neto') ?? 0.0);

        $honorariosAbogados469 = 0.0;
        if ($plan128 > 0.0) {
            $honorariosAbogados469 += ($plan128 + $guardado439);
        }
        if ($plan129 > 0.0) {
            $honorariosAbogados469 += $plan129;
        }

        return [
            451 => round($planContraCompras, 4), // COMPRAS GAS L.P. (C-Costos)
            452 => 0.0,                          // TRAGAMEX
            453 => $sumGastos([150]),            // GASTOS DE VIAJES SOCIOS (0806-0006-0004)
            454 => $sumGastos([105]),            // UNIFORMES (0806-0001-0005)
            455 => $sumGastos([161]),            // HONORARIOS CORPORATIVOS (0806-0009-0001-0001 CAS y CAE)
            456 => $sumGastos([101, 102, 103, 104, 106, 107, 108, 109, 110, 111, 112, 113]), // SUELDOS Y PRESTACIONES
            457 => 0.0,                          // SUELDO SUBDIRECCION (desglose manual de Gastos Personal)
            458 => $sumGastos([147]),            // ATENCION CLIENTES (0806-0006-0001)
            459 => $sumGastos([156]),            // NO DEDUCIBLES (0806-0010-0008)
            460 => round($sumaRtNoUbo, 4),       // OTROS INGRESOS POR RT (NO AFECTAN UBO) (Conceptos 421..426)
            461 => $sumGastos([119, 120, 121, 122, 123, 124, 125, 310, 313, 314]), // MTTO PLANTA Y CILINDROS
            462 => $sumGastos([114, 115, 311, 312]), // MTTO DE VEHICULOS
            463 => $sumGastos([126]),            // SEGUROS Y FIANZAS, TEN (0806-0009-0002 SEGUROS y FIANZAS)
            464 => round($impuestosMunContra, 4),// IMPUESTOS MUNICIPALES ESTATALES (0806-0009-0003-0002 cuando > 0)
            465 => $sumGastos([138, 139, 140, 142, 144, 308, 309]), // SERVICIOS DIVERSOS (0806-0009-0010)
            466 => $sumGastos([136]),            // CUOTAS Y SUSCRIPCIONES (0806-0009-0007)
            467 => $sumGastos([127]),            // IMPUESTOS VEHICULOS (0806-0009-0003-0001 TENENCIAS)
            468 => $sumGastos([133, 134, 145, 146, 149, 151, 152, 153, 154, 155, 157, 158, 159, 160]), // OTROS GASTOS
            469 => round($honorariosAbogados469, 4), // HONORARIOS ABOGADOS (0806-0009-0001-0002 / 0003)
            470 => $sumGastos([148]),            // TELEFONIA Y ENLACES (0806-0006-0002)
            471 => $sumGastos([130, 131, 132, 143]), // OTROS HONORARIOS (PF, PM, Admón Préstamos, Mediación)
            472 => $sumGastos([135, 141]),       // GASTOS POR FLETES Y PAQUETERIA
        ];
    }

    /**
     * Calcula la Utilidad Neta del Estado de Resultados Contable desde Balanza (si hay Balanza cargada):
     * Ingresos (702) + Otros Ingresos (704) + Desctos s/Compra (706)
     * - Costo de Ventas (802) - Desctos s/Venta (804) - Gastos de Operación (806) - Gastos Financieros (808) - Impuestos (810 + 812).
     */
    private function calcularUtilidadNetaEstadoResultados($saldosBalanza, float $impuestosCedula): ?float
    {
        $getMayor = function (string $cta) use ($saldosBalanza) {
            return $saldosBalanza->get($cta)
                ?? $saldosBalanza->get('0' . $cta)
                ?? $saldosBalanza->get($cta . '.0');
        };

        $m702 = $getMayor('702');
        $m802 = $getMayor('802') ?? $saldosBalanza->get('0802-0001');
        $m806 = $getMayor('806');

        // Si no hay cuentas de resultados en balanza, devolver null
        if (!$m702 && !$m802 && !$m806) {
            return null;
        }

        $abonoMenosCargo = fn ($m): float => $m ? ((float) $m->abonos - (float) $m->cargos) : 0.0;
        $cargoMenosAbono = fn ($m): float => $m ? ((float) $m->cargos - (float) $m->abonos) : 0.0;

        $ingresos702 = $m702
            ? $abonoMenosCargo($m702)
            : ($abonoMenosCargo($saldosBalanza->get('0702-0001'))
                + $abonoMenosCargo($saldosBalanza->get('0702-0002'))
                + $abonoMenosCargo($saldosBalanza->get('0702-8000')));

        $otrosIng704 = $abonoMenosCargo($getMayor('704'));
        $desctos706  = $abonoMenosCargo($getMayor('706'));
        $costo802    = $cargoMenosAbono($m802);
        $desctos804  = $cargoMenosAbono($getMayor('804'));
        $gastos806   = $cargoMenosAbono($m806);
        $gastos808   = $cargoMenosAbono($getMayor('808'));

        return round(
            $ingresos702 + $otrosIng704 + $desctos706
            - $costo802 - $desctos804 - $gastos806 - $gastos808 - $impuestosCedula,
            2
        );
    }

    private function etiquetaOrigenPlanFavor(int $conceptoId): ?string
    {
        return match ($conceptoId) {
            432 => 'C-Ingresos: 0704-0003 Venta de Activo Fijo',
            434 => 'C-Ingresos: 0704-0005 Otros Ingresos ($30,000)',
            435 => 'C-Otros: 812 Provisión PTU',
            436 => 'C-Gastos: 0806-0009-0003-0002 Imp. Estatales y Mun. (-)',
            437 => 'C-Otros: -1 × Gastos Prorrateados Base',
            439 => 'C-Gastos: 0806-0009-0001-0002 Honorarios (-)',
            441 => 'C-Ingresos: 0704-0004 Recup. Ctas Incobrables',
            442 => 'C-Ingresos: 0704-0002 Productos Financieros',
            default => null,
        };
    }

    private function etiquetaOrigenPlanContra(int $conceptoId): ?string
    {
        return match ($conceptoId) {
            451 => 'C-Costos: Plan en Contra Compras Gas L.P.',
            453 => 'C-Gastos: 0806-0006-0004 Gastos de Viaje',
            454 => 'C-Gastos: 0806-0001-0005 Uniformes',
            455 => 'C-Gastos: 0806-0009-0001-0001 CAS y CAE',
            456 => 'C-Gastos: Grupo Personal (0806-0001/0002)',
            457 => 'Desglose de Gastos Personal (Subdirección)',
            458 => 'C-Gastos: 0806-0006-0001 Atención a Clientes',
            459 => 'C-Gastos: 0806-0010-0008 No Deducibles',
            460 => 'C-Otros: Subtotal Otros Ingresos por RT (No UBO)',
            461 => 'C-Gastos: 0806-0004-0003 Aseo y Manto. Planta',
            462 => 'C-Gastos: 0806-0003-0002 Reparaciones y Mtto. Vehículos',
            463 => 'C-Gastos: 0806-0009-0002 Seguros y Fianzas',
            464 => 'C-Gastos: 0806-0009-0003-0002 Imp. Estatales y Mun. (+)',
            465 => 'C-Gastos: 0806-0009-0010 Servicios Diversos',
            466 => 'C-Gastos: 0806-0009-0007 Cuotas y Suscripciones',
            467 => 'C-Gastos: 0806-0009-0003-0001 Tenencias / Imp. Vehículos',
            468 => 'C-Gastos: Otros Complementarios',
            469 => 'C-Gastos: 0806-0009-0001-0002/0003 Honorarios Abogados',
            470 => 'C-Gastos: 0806-0006-0002 Telefonía y Enlaces',
            471 => 'C-Gastos: 0806-0009-0001-0004/0005 Otros Honorarios',
            472 => 'C-Gastos: 0806-0009-0006 Fletes y Paquetería',
            default => null,
        };
    }
}
