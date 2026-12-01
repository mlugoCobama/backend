<?php

namespace Modules\Ubos\Services;

use Modules\Ubos\Models\CatRubroUbo;
use Modules\Ubos\Models\CedulaCostoInventario;
use Modules\Ubos\Models\CedulaGastoConciliacion;
use Modules\Ubos\Models\CedulaOtroRubro;
use Modules\Ubos\Models\CedulaVentaDetalle;
use Modules\Ubos\Models\CompraEmbarque;
use Modules\Ubos\Models\PeriodoMensual;
use Modules\Ubos\Models\UboSnapshotMensual;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UboCalculatorService
{
   /**
     * Recalcula la cascada completa de UBO (62 renglones: base + subtotales + proveedores)
     * desde el mes indicado hasta Diciembre del mismo año para mantener el Acumulado YTD
     * pre-calculado en `ubo_snapshot_mensual`.
     */
    public function recalcularDesdeMes(int $unidadOperativaId, int $anio, int $mesInicio = 1): void
    {
        $periodos = PeriodoMensual::where('unidad_operativa_id', $unidadOperativaId)
            ->where('anio', $anio)
            ->orderBy('mes')
            ->get()
            ->keyBy('mes');
        
        if ($periodos->isEmpty()) {
            return;
        }
       
        $giroId = $periodos->first()->giro_id;
        $rubros = CatRubroUbo::where('giro_id', $giroId)->orderBy('orden_visual')->get()->keyBy('id');

        // Acumuladores anuales (Enero a Mes M) para los rubros base
        $acumPesos = [];
        $acumVol   = [];
        $eneroInvInicialPesos = null;
        $eneroInvInicialVol   = null;

        $upsertsSnapshot = [];

        for ($m = 1; $m <= 12; $m++) {
            /** @var PeriodoMensual|null $periodo */
            $periodo = $periodos->get($m);

            if (!$periodo) {
                continue;
            }

            // 1. Extraer los valores mensuales de los rubros base (IDs 2 al 50) desde las cédulas
            [$mesPesos, $mesVol] = $this->extraerRubrosBaseDelMes($periodo);

            // Guardar el Inventario Inicial del primer mes activo del año para el Acumulado YTD (modo SALDO_ENERO)
            if ($eneroInvInicialPesos === null && ($mesPesos[12] > 0 || $mesVol[12] > 0)) {
                $eneroInvInicialPesos = $mesPesos[12];
                $eneroInvInicialVol   = $mesVol[12];
            }

            // 2. Actualizar acumuladores YTD de los rubros base (IDs 2 al 50)
            foreach ($rubros as $id => $rubro) {
                if ($id >= 100) {
                    continue; // Los subtotales 101..114 se calculan por fórmula en el paso 3
                }

                $p = $mesPesos[$id] ?? 0.0;
                $v = $mesVol[$id] ?? 0.0;

                if ($rubro->modo_acumulado === 'SALDO_ENERO') {
                    // Rubro 12: Inv. Inicial en vista acumulada conserva el inventario inicial de Enero
                    $acumPesos[$id] = ($p > 0 || $v > 0) ? ($eneroInvInicialPesos ?? 0.0) : 0.0;
                    $acumVol[$id]   = ($p > 0 || $v > 0) ? ($eneroInvInicialVol ?? 0.0) : 0.0;
                } elseif ($rubro->modo_acumulado === 'SALDO_ACTUAL') {
                    // Rubro 17: Inv. Final en vista acumulada toma el inventario final del mes corte
                    $acumPesos[$id] = $p;
                    $acumVol[$id]   = $v;
                } else {
                    // SUMA normal de Enero al mes M
                    $acumPesos[$id] = ($acumPesos[$id] ?? 0.0) + $p;
                    $acumVol[$id]   = ($acumVol[$id] ?? 0.0) + $v;
                }
            }

            // 3. Calcular toda la cascada de Subtotales y Totales (IDs 101..114) para MES y para ACUMULADO
            $this->aplicarFormulasCascada($mesPesos, $mesVol);
            $this->aplicarFormulasCascada($acumPesos, $acumVol);

            // 4. Si este mes es >= $mesInicio, preparar filas para el Bulk Upsert en ubo_snapshot_mensual
            if ($m >= $mesInicio) {
                foreach ($rubros as $id => $rubro) {
                    $mp = round($mesPesos[$id] ?? 0.0, 4);
                    $mv = round($mesVol[$id] ?? 0.0, 4);
                    $mu = $this->calcularUnitario($rubro, $mp, $mv, $mesVol[101] ?? 0.0, $mesPesos[44] ?? 0.0);

                    $ap = round($acumPesos[$id] ?? 0.0, 4);
                    $av = round($acumVol[$id] ?? 0.0, 4);
                    $au = $this->calcularUnitario($rubro, $ap, $av, $acumVol[101] ?? 0.0, $acumPesos[44] ?? 0.0);

                    $upsertsSnapshot[] = [
                        'giro_id'             => $giroId,
                        'anio'                => $anio,
                        'mes'                 => $m,
                        'unidad_operativa_id' => $unidadOperativaId,
                        'rubro_id'            => $id,
                        'periodo_id'          => $periodo->id,
                        'mes_pesos'           => $mp,
                        'mes_volumen'         => $mv,
                        'mes_uni'             => round($mu, 6),
                        'acum_pesos'          => $ap,
                        'acum_volumen'        => $av,
                        'acum_uni'            => round($au, 6),
                    ];
                }

                $periodo->update(['calculado_at' => now()]);
            }
        }

        // 5. Ejecutar un único Bulk Upsert transaccional en la conexión 'ubos'
        if (!empty($upsertsSnapshot)) {
            DB::connection('ubos')->transaction(function () use ($upsertsSnapshot) {
                foreach (array_chunk($upsertsSnapshot, 500) as $chunk) {
                    UboSnapshotMensual::upsert(
                        $chunk,
                        ['unidad_operativa_id', 'anio', 'mes', 'rubro_id'],
                        ['periodo_id', 'mes_pesos', 'mes_volumen', 'mes_uni', 'acum_pesos', 'acum_volumen', 'acum_uni']
                    );
                }
            });
        }

        // 6. Invalidar caché del año/giro para que las lecturas reflejen el cambio al instante
        Cache::forget("ubo_anual:{$unidadOperativaId}:{$anio}");
        for ($m = $mesInicio; $m <= 12; $m++) {
            Cache::forget("ubo_consolidado:{$giroId}:{$anio}:{$m}");
        }
    }

    /**
     * Extrae de las tablas de cédulas los importes ($) y volúmenes (KG/LT) de los rubros 2 al 50.
     *
     * @return array{0: array<int, float>, 1: array<int, float>} [$pesos, $volumen]
     */
    private function extraerRubrosBaseDelMes(PeriodoMensual $periodo): array
    {
        $pesos = array_fill(2, 49, 0.0);
        $vol   = array_fill(2, 49, 0.0);

        // Rubro 44: Días del mes
        $pesos[44] = (float) $periodo->dias_habiles;

        // A. VENTAS (Rubros 2..7 Normales, 8 EFE, 9 Intercias)
        $ventas = CedulaVentaDetalle::where('periodo_id', $periodo->id)->get();
        foreach ($ventas as $v) {
            if ($v->es_efe) {
                // Suma al Rubro 8 (E.F.E.)
                $pesos[8] += (float) $v->importe_pesos;
                $vol[8]   += (float) $v->volumen_kg_lt;
            } else {
                $rId = (int) $v->rubro_ubo_id;
                $pesos[$rId] = ($pesos[$rId] ?? 0.0) + (float) $v->importe_pesos;
                $vol[$rId]   = ($vol[$rId] ?? 0.0) + (float) $v->volumen_kg_lt;
            }
        }

        // B. COSTO E INVENTARIOS (Rubros 12..17)
        $costo = CedulaCostoInventario::find($periodo->id);
        if ($costo) {
            $pesos[12] = (float) $costo->inv_inicial_pesos;
            $vol[12]   = (float) $costo->inv_inicial_vol;

            $pesos[13] = (float) $costo->compras_pesos;
            $vol[13]   = (float) $costo->compras_vol;

            $pesos[14] = (float) $costo->estrategias_t_pesos;
            $vol[14]   = (float) $costo->estrategias_t_vol;

            $bonifPesos = (float) $costo->bonificacion_invalle_pesos != 0.0
                ? (float) $costo->bonificacion_invalle_pesos
                : (float) $costo->notas_credito_pesos;
            $bonifVol = (float) $costo->bonificacion_invalle_vol != 0.0
                ? (float) $costo->bonificacion_invalle_vol
                : (float) $costo->notas_credito_vol;

            $pesos[15] = $bonifPesos + (float) $costo->descuentos_compra_pesos;
            $vol[15]   = $bonifVol;

            $pesos[16] = (float) $costo->autoconsumo_pesos;
            $vol[16]   = (float) $costo->autoconsumo_vol;

            $pesos[17] = (float) $costo->inv_final_pesos;
            $vol[17]   = (float) $costo->inv_final_vol;
        }

        // C. GASTOS OPERATIVOS Y POST-UBO (Rubros 18..27 y 30..34)
        $gastosPorRubro = DB::connection('ubos')->table('cedula_gastos_conciliacion as g')
            ->join('cat_conceptos_cedula as c', 'c.id', '=', 'g.concepto_id')
            ->where('g.periodo_id', $periodo->id)
            ->whereNotNull('c.rubro_ubo_id')
            ->groupBy('c.rubro_ubo_id')
            ->selectRaw('c.rubro_ubo_id, SUM(g.total_ubo) as suma_total_ubo, SUM(g.conciliable_ubo) as suma_conciliable, SUM(g.planeacion_contra) as suma_plan_contra, SUM(g.importe_rt) as suma_rt')
            ->get();

        $conciliableCae      = 0.0;
        $rtSueldos           = 0.0;
        $sumaPlanContraGasto = 0.0;

        foreach ($gastosPorRubro as $row) {
            $rId = (int) $row->rubro_ubo_id;
            $pesos[$rId] = (float) $row->suma_total_ubo;
            $sumaPlanContraGasto += (float) $row->suma_plan_contra;

            if ($rId === 27) {
                $conciliableCae = (float) $row->suma_conciliable;
            }
            if ($rId === 18) {
                $rtSueldos = (float) $row->suma_rt;
            }
        }

        // D. OTROS RUBROS, RT EGRESOS/INGRESOS Y PLANEACIÓN (Rubros 10, 11, 28, 29, 35, 36, 40, 41)
        $otrosPorRubro = DB::connection('ubos')->table('cedula_otros_rubros as o')
            ->join('cat_conceptos_cedula as c', 'c.id', '=', 'o.concepto_id')
            ->where('o.periodo_id', $periodo->id)
            ->whereNotNull('c.rubro_ubo_id')
            ->groupBy('c.rubro_ubo_id')
            ->selectRaw('c.rubro_ubo_id, SUM(o.importe_neto) as suma_neto, SUM(o.planeacion_favor) as suma_plan_favor')
            ->get();

        $planFavorOtrosIngresos = 0.0;
        foreach ($otrosPorRubro as $row) {
            $rId = (int) $row->rubro_ubo_id;
            $pesos[$rId] = (float) $row->suma_neto;
            if (in_array($rId, [10, 11], true)) {
                $planFavorOtrosIngresos += (float) $row->suma_plan_favor;
            }
        }

        // Sincronización automática de Planeación a Favor (Rubro 40) y Planeación en Contra (Rubro 41) desde las cédulas
        $planFavorCalculado = $planFavorOtrosIngresos + (float) ($periodo->ventas_intercias_plan_favor ?? 0.0);
        if (($pesos[40] ?? 0.0) == 0.0 && $planFavorCalculado != 0.0) {
            $pesos[40] = $planFavorCalculado;
        }

        $planContraCalculado = $sumaPlanContraGasto + ($costo ? (float) $costo->plan_en_contra_pesos : 0.0);
        if (($pesos[41] ?? 0.0) == 0.0 && $planContraCalculado != 0.0) {
            $pesos[41] = $planContraCalculado;
        }

        // Regla Exacta Excel Gaseras:
        // Rubro 37 (Gastos Prorrateados) = Gastos Prorrateados Cédula Otros (negativo) - Conciliable UBO de CAS/CAE
        $pesos[37] = (float) $periodo->gastos_prorrateados_base - $conciliableCae;

        // Rubro 38 (Total Ingresos EFE):
        // En el Excel de Gaseras, el Ingreso EFE que va debajo de U.N.O. (Cédula Otros Rubros)
        // es igual a las Ventas EFE (Rubro 8) menos la comisión/ajuste o el monto explícito en total_efe_reporte_pesos.
        if ($periodo->total_efe_reporte_pesos != 0) {
            $pesos[38] = (float) $periodo->total_efe_reporte_pesos;
        } elseif ($periodo->total_efe_reporte_validacion != 0) {
            $pesos[38] = (float) $periodo->total_efe_reporte_validacion;
        } else {
            $pesos[38] = $pesos[8] ?? 0.0;
        }

        // Rubro 39 (Total Egresos EFE) = RT de Sueldos (Concepto 101) + Egresos EFE (Rubro 28)
        $pesos[39] = (float) $periodo->total_gastos_rt_efe ?? 0.0;

        // E. DESGLOSE DE COMPRAS POR PROVEEDOR (Rubros 45 al 50 en $ y Vol)
        $comprasProv = DB::connection('ubos')->table('compras_embarques as ce')
            ->join('cat_proveedores_gas as p', 'p.id', '=', 'ce.proveedor_id')
            ->where('ce.periodo_id', $periodo->id)
            ->groupBy('p.rubro_ubo_id')
            ->selectRaw('p.rubro_ubo_id, SUM(ce.importe_pesos) as suma_pesos, SUM(ce.volumen_kg_lt) as suma_vol')
            ->get();

        foreach ($comprasProv as $cp) {
            $rId = (int) $cp->rubro_ubo_id;
            $pesos[$rId] = (float) $cp->suma_pesos;
            $vol[$rId]   = (float) $cp->suma_vol;
        }

        return [$pesos, $vol];
    }

    /**
     * Aplica las fórmulas exactas de la cascada del Excel UBO sobre el arreglo de pesos y volumen.
     */
    private function aplicarFormulasCascada(array &$p, array &$v): void
    {
        // 101: Sub-Total Ventas = Suma(Rubros 2 al 8)
        $p[101] = ($p[2] ?? 0) + ($p[3] ?? 0) + ($p[4] ?? 0) + ($p[5] ?? 0) + ($p[6] ?? 0) + ($p[7] ?? 0) + ($p[8] ?? 0);
        $v[101] = ($v[2] ?? 0) + ($v[3] ?? 0) + ($v[4] ?? 0) + ($v[5] ?? 0) + ($v[6] ?? 0) + ($v[7] ?? 0) + ($v[8] ?? 0);

        // 44: Volumen en encabezado guarda los KGS/LTS por Día = Sub-Total Ventas Vol / Días Hábiles
        $v[44] = ($p[44] ?? 0) > 0 ? ($v[101] / $p[44]) : 0.0;

        // 102: Total Ingresos = Sub-Total Ventas + Intercias (9) + Prod Financ (10) + Varios (11)
        $p[102] = $p[101] + ($p[9] ?? 0) + ($p[10] ?? 0) + ($p[11] ?? 0);
        $v[102] = $v[101] + ($v[9] ?? 0);

        // 103: Total Costo = Inv Inicial (12) + Compras (13) + Estrat T (14) - Bonif (15) - Autoconsumo (16) - Inv Final (17)
        $p[103] = ($p[12] ?? 0) + ($p[13] ?? 0) + ($p[14] ?? 0) - ($p[15] ?? 0) - ($p[16] ?? 0) - ($p[17] ?? 0);
        $v[103] = ($v[12] ?? 0) + ($v[13] ?? 0) + ($v[14] ?? 0) - ($v[15] ?? 0) - ($v[16] ?? 0) - ($v[17] ?? 0);

        // 104: U. B. (Utilidad Bruta) = Total Ingresos - Total Costo
        $p[104] = $p[102] - $p[103];
        $v[104] = 0.0;

        // 105: TOTAL GASTOS = Suma(18..28) - Otros Ingresos EFE (29)
        $sumaGastos = 0.0;
        for ($i = 18; $i <= 28; $i++) {
            $sumaGastos += ($p[$i] ?? 0.0);
        }
        $p[105] = $sumaGastos - ($p[29] ?? 0.0);
        $v[105] = 0.0;

        // 106: U. B. O. = U.B. (104) - TOTAL GASTOS (105)
        $p[106] = $p[104] - $p[105];
        $v[106] = 0.0;

        // 107: U. B. O. NETO = U.B.O. (106) - Suma(30..34: Depreciaciones, Arrend, Cilindros, Mtto)
        $postUbo = ($p[30] ?? 0) + ($p[31] ?? 0) + ($p[32] ?? 0) + ($p[33] ?? 0) + ($p[34] ?? 0);
        $p[107] = $p[106] - $postUbo;
        $v[107] = 0.0;

        // 108: U. N. O. = U.B.O. NETO (107) - Impuestos (35) + Ut. Extraordinaria (36) + Gastos Prorrateados (37, que es negativo)
        $p[108] = $p[107] - ($p[35] ?? 0) + ($p[36] ?? 0) + ($p[37] ?? 0);
        $v[108] = 0.0;

        // 109: EFE Neto = Total Ingresos EFE (38) - Total Egresos EFE (39)
        $p[109] = ($p[38] ?? 0) - ($p[39] ?? 0);
        $v[109] = 0.0;

        // 110: RT Neto = EFE Neto (109) - Planeación a Favor (40) + Planeación en Contra (41)
        $p[110] = $p[109] - ($p[40] ?? 0) + ($p[41] ?? 0);
        $v[110] = 0.0;

        // 111: Neto Contable = U.N.O. (108) - RT Neto (110)
        $p[111] = $p[108] - $p[110];
        $v[111] = 0.0;

        // 112: RESULTADO PRE BAL. DIV. = Neto Contable (111) + Ajustes Favor Aud (42) - Ajustes Contra Aud (43)
        $p[112] = $p[111] + ($p[42] ?? 0) - ($p[43] ?? 0);
        $v[112] = 0.0;

        // 113: RESULTADO REV BAL. DIV. = RT Neto (110)
        $p[113] = $p[110];
        $v[113] = 0.0;

        // 114: RESULTADO TOT BAL. DIV. = RESULTADO PRE BAL. DIV. (112) + RESULTADO REV BAL. DIV. (113)
        $p[114] = $p[112] + $p[113];
        $v[114] = 0.0;
    }

    /**
     * Calcula el factor unitario (UNI) según la regla de cada rubro:
     * - En Ventas y Costos: Importe Propio / Volumen Propio
     * - En U.B., Gastos, UBO, UNO, RT, Contable: Importe / Volumen de Sub-Total Ventas (Rubro 101)
     */
    private function calcularUnitario(CatRubroUbo $rubro, float $importe, float $volumenPropio, float $subtotalVentasVol, float $diasMes): float
    {
        return match ($rubro->denominador_uni) {
            'VOLUMEN_PROPIO'      => $volumenPropio != 0.0 ? ($importe / $volumenPropio) : 0.0,
            'SUBTOTAL_VENTAS_VOL' => $subtotalVentasVol != 0.0 ? ($importe / $subtotalVentasVol) : 0.0,
            'DIAS_MES'            => $diasMes != 0.0 ? ($subtotalVentasVol / $diasMes) : 0.0,
            default               => 0.0,
        };
    }
}
