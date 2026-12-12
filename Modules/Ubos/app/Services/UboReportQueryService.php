<?php

namespace Modules\Ubos\Services;

use Modules\Ubos\Models\CatRubroUbo;
use Modules\Ubos\Models\UnidadOperativa;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class UboReportQueryService
{
    private function db(): \Illuminate\Database\ConnectionInterface
    {
        return DB::connection('ubos');
    }

    /**
     * 1. REPORTE ESTRELLA: Sábana Consolidada de las 14 Plantas (Mes + Acumulado YTD + Gran Total Consolidado).
     * Lee exclusivamente el índice cubriente `idx_consolidado_14_plantas` en < 5 milisegundos.
     */
    public function obtenerConsolidadoMultiPlanta(int $giroId, int $anio, int $mes): array
    {
        $cacheKey = "ubo_consolidado:{$giroId}:{$anio}:{$mes}";

        return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($giroId, $anio, $mes) {
            $plantas = UnidadOperativa::where('giro_id', $giroId)
                ->where('activo', true)
                ->orderBy('orden_consolidado')
                ->get(['id', 'codigo', 'nombre', 'unidad_medida', 'orden_consolidado']);

            $rubros = CatRubroUbo::where('giro_id', $giroId)
                ->orderBy('orden_visual')
                ->get();

            // Una sola consulta sobre el Covering Index de ubo_snapshot_mensual
            $celdas = $this->db()->table('ubo_snapshot_mensual')
                ->where('giro_id', $giroId)
                ->where('anio', $anio)
                ->where('mes', $mes)
                ->select([
                    'rubro_id',
                    'unidad_operativa_id',
                    'mes_pesos',
                    'mes_volumen',
                    'mes_uni',
                    'acum_pesos',
                    'acum_volumen',
                    'acum_uni',
                ])
                ->get()
                ->groupBy('rubro_id');

            // Obtener el volumen de Sub-Total Ventas (Rubro 101) consolidado para calcular el UNI del Gran Total
            $volSubtotalVentasConsMes  = $celdas->get(101)?->sum('mes_volumen') ?? 0.0;
            $volSubtotalVentasConsAcum = $celdas->get(101)?->sum('acum_volumen') ?? 0.0;

            $renglones = [];
            foreach ($rubros as $rubro) {
                $filasRubro = $celdas->get($rubro->id, collect())->keyBy('unidad_operativa_id');

                $porPlanta    = [];
                $consMesPesos = 0.0;
                $consMesVol   = 0.0;
                $consAcumPesos = 0.0;
                $consAcumVol   = 0.0;

                foreach ($plantas as $planta) {
                    $c = $filasRubro->get($planta->id);
                    $mp = $c ? (float) $c->mes_pesos : 0.0;
                    $mv = $c ? (float) $c->mes_volumen : 0.0;
                    $mu = $c ? (float) $c->mes_uni : 0.0;
                    $ap = $c ? (float) $c->acum_pesos : 0.0;
                    $av = $c ? (float) $c->acum_volumen : 0.0;
                    $au = $c ? (float) $c->acum_uni : 0.0;

                    $consMesPesos  += $mp;
                    $consMesVol    += $mv;
                    $consAcumPesos += $ap;
                    $consAcumVol   += $av;

                    $porPlanta[$planta->id] = [
                        'mes_pesos'    => $mp,
                        'mes_volumen'  => $mv,
                        'mes_uni'      => $mu,
                        'acum_pesos'   => $ap,
                        'acum_volumen' => $av,
                        'acum_uni'     => $au,
                    ];
                }

                // Calcular factor UNI del Gran Total Consolidado de las 14 plantas
                $consMesUni = match ($rubro->denominador_uni) {
                    'VOLUMEN_PROPIO'      => $consMesVol != 0 ? ($consMesPesos / $consMesVol) : 0.0,
                    'SUBTOTAL_VENTAS_VOL' => $volSubtotalVentasConsMes != 0 ? ($consMesPesos / $volSubtotalVentasConsMes) : 0.0,
                    default               => 0.0,
                };

                $consAcumUni = match ($rubro->denominador_uni) {
                    'VOLUMEN_PROPIO'      => $consAcumVol != 0 ? ($consAcumPesos / $consAcumVol) : 0.0,
                    'SUBTOTAL_VENTAS_VOL' => $volSubtotalVentasConsAcum != 0 ? ($consAcumPesos / $volSubtotalVentasConsAcum) : 0.0,
                    default               => 0.0,
                };

                $renglones[] = [
                    'rubro_id'       => $rubro->id,
                    'clave'          => $rubro->clave,
                    'nombre'         => $rubro->nombre,
                    'seccion'        => $rubro->seccion,
                    'tipo_renglon'   => $rubro->tipo_renglon,
                    'signo'          => $rubro->signo,
                    'maneja_volumen' => $rubro->maneja_volumen,
                    'plantas'        => $porPlanta,
                    'consolidado'    => [
                        'mes_pesos'    => round($consMesPesos, 2),
                        'mes_volumen'  => round($consMesVol, 2),
                        'mes_uni'      => round($consMesUni, 4),
                        'acum_pesos'   => round($consAcumPesos, 2),
                        'acum_volumen' => round($consAcumVol, 2),
                        'acum_uni'     => round($consAcumUni, 4),
                    ],
                ];
            }

            return [
                'giro_id'   => $giroId,
                'anio'      => $anio,
                'mes'       => $mes,
                'plantas'   => $plantas,
                'renglones' => $renglones,
            ];
        });
    }

    /**
     * 2. SÁBANA ANUAL DE 1 PLANTA (Enero a Diciembre + Acumulado):
     * Devuelve tanto la vista MENSUAL como la vista ACUMULADA (las 2 primeras pestañas del Excel)
     * leyendo el índice `idx_anual_individual`.
     */
    public function obtenerSabanaAnualPlanta(int $unidadOperativaId, int $anio, bool $forzarRecalculo = false): array
    {
        $cacheKey = "ubo_anual:{$unidadOperativaId}:{$anio}";

        if ($forzarRecalculo) {
            app(UboCalculatorService::class)->recalcularDesdeMes($unidadOperativaId, $anio, 1);
            Cache::forget($cacheKey);
        }

        return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($unidadOperativaId, $anio) {
            $planta = UnidadOperativa::with('empresa')->findOrFail($unidadOperativaId);
            $rubros = CatRubroUbo::where('giro_id', $planta->giro_id)->orderBy('orden_visual')->get();

            $tieneSnapshots = $this->db()->table('ubo_snapshot_mensual')
                ->where('unidad_operativa_id', $unidadOperativaId)
                ->where('anio', $anio)
                ->exists();

            if (!$tieneSnapshots) {
                app(UboCalculatorService::class)->recalcularDesdeMes($unidadOperativaId, $anio, 1);
            }

            $celdas = $this->db()->table('ubo_snapshot_mensual')
                ->where('unidad_operativa_id', $unidadOperativaId)
                ->where('anio', $anio)
                ->get()
                ->groupBy('rubro_id');

            // Determinar el último mes con actividad para mostrarlo en la columna "ACUMULADO" general
            $ultimoMesConDatos = (int) ($this->db()->table('ubo_snapshot_mensual')
                ->where('unidad_operativa_id', $unidadOperativaId)
                ->where('anio', $anio)
                ->whereIn('rubro_id', [101, 102, 103, 105])
                ->where(function ($q) {
                    $q->where('mes_pesos', '!=', 0)->orWhere('mes_volumen', '!=', 0);
                })
                ->max('mes') ?? 1);

            $renglones = [];
            foreach ($rubros as $rubro) {
                $porMes = $celdas->get($rubro->id, collect())->keyBy('mes');
                $mesesData = [];

                for ($m = 1; $m <= 12; $m++) {
                    $c = $porMes->get($m);
                    $mesesData[$m] = [
                        'mes_pesos'    => $c ? round((float) $c->mes_pesos, 2) : 0.0,
                        'mes_volumen'  => $c ? round((float) $c->mes_volumen, 2) : 0.0,
                        'mes_uni'      => $c ? round((float) $c->mes_uni, 4) : 0.0,
                        'acum_pesos'   => $c ? round((float) $c->acum_pesos, 2) : 0.0,
                        'acum_volumen' => $c ? round((float) $c->acum_volumen, 2) : 0.0,
                        'acum_uni'     => $c ? round((float) $c->acum_uni, 4) : 0.0,
                    ];
                }

                $corteAnual = $mesesData[$ultimoMesConDatos] ?? $mesesData[1];

                $renglones[] = [
                    'rubro_id'        => $rubro->id,
                    'codigo_bd_excel' => $rubro->codigo_bd_excel,
                    'clave'           => $rubro->clave,
                    'nombre'          => $rubro->nombre,
                    'seccion'         => $rubro->seccion,
                    'tipo_renglon'    => $rubro->tipo_renglon,
                    'signo'           => $rubro->signo,
                    'maneja_volumen'  => (bool) $rubro->maneja_volumen,
                    'denominador_uni' => $rubro->denominador_uni,
                    'orden_visual'    => $rubro->orden_visual,
                    'acumulado_corte' => [
                        'pesos'            => $corteAnual['acum_pesos'],
                        'volumen'          => $corteAnual['acum_volumen'],
                        'uni'              => $corteAnual['acum_uni'],
                        'promedio_pesos'   => $ultimoMesConDatos > 0 ? round($corteAnual['acum_pesos'] / $ultimoMesConDatos, 2) : 0.0,
                        'promedio_volumen' => $ultimoMesConDatos > 0 ? round($corteAnual['acum_volumen'] / $ultimoMesConDatos, 2) : 0.0,
                    ],
                    'meses'           => $mesesData,
                ];
            }

            return [
                'planta'             => $planta,
                'anio'               => $anio,
                'ultimo_mes_operado' => $ultimoMesConDatos,
                'renglones'          => $renglones,
            ];
        });
    }

    /**
     * Orden exacto de renglones tal como aparece en la pestaña "UBO MES vs MES" del Excel:
     * - Los 6 proveedores (45..50) van inmediatamente debajo de 13 (Compras) y antes de 14 (Estrategias T).
     * - "Rto" va inmediatamente debajo de 101 (Sub-Total Ventas).
     * - "Efic" va inmediatamente debajo de 103 (Total Costo).
     * - El renglón 44 (Días del Mes) se entrega en `encabezado_dias` (arriba de los bloques MES ACTUAL / MES ANTERIOR / DIFERENCIA).
     */
    private function ordenarRubrosFormatoExcel(\Illuminate\Support\Collection $rubros): \Illuminate\Support\Collection
    {
        $ordenIds = [
            // VENTAS E INGRESOS
            2, 3, 4, 5, 6, 7, 8, 101,
            9, 10, 11, 102,
            // COSTO (con desglose de proveedores 45..50 justo debajo de 13 Compras)
            12, 13, 45, 46, 47, 48, 49, 50, 14, 15, 16, 17, 103,
            // UTILIDAD BRUTA
            104,
            // GASTOS OPERATIVOS
            18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 28, 29, 105,
            // CASCADA UBO -> UBO NETO
            106, 30, 31, 32, 33, 34, 107,
            // OTROS -> UNO -> CONCILIACIÓN CONTABLE Y BALANZA DIVIDIDA
            35, 36, 37, 108,
            38, 39, 109,
            40, 41, 110,
            111,
            42, 43, 112, 113, 114,
        ];

        $posiciones = array_flip($ordenIds);

        return $rubros
            ->filter(fn ($r) => (int) $r->id !== 44)
            ->sortBy(fn ($r) => $posiciones[(int) $r->id] ?? (1000 + (int) $r->orden_visual))
            ->values();
    }

    /**
     * Metadatos visuales idénticos a las columnas A..E de la hoja "UBO MES vs MES"
     */
    private function enriquecerMetadatosExcel(object $rubro): array
    {
        $id = (int) $rubro->id;

        $codigosKg = [
            45 => '18.0',
            46 => '19.0',
            47 => '20.0',
            48 => '21.0',
            49 => '22.0',
            50 => '23.0',
        ];

        $etiquetasSeccion = [
            12 => 'COSTO',
            18 => 'GASTOS',
            35 => 'OTROS',
        ];

        $esTotalCascada = in_array($id, [104, 106, 107, 108, 109, 110, 111, 112, 113, 114], true);
        $esAjusteAuditoria = in_array($id, [42, 43], true);

        $signoCascada = null;
        $signoRubro   = null;

        if ($esTotalCascada || $esAjusteAuditoria) {
            $signoCascada = $rubro->signo;
        } elseif (!in_array($id, [45, 46, 47, 48, 49, 50], true)) {
            $signoRubro = $rubro->signo;
        }

        $codigoBd = $rubro->codigo_bd_excel !== null
            ? number_format((float) $rubro->codigo_bd_excel, 1, '.', '')
            : null;

        return [
            'codigo_kg_excel'  => $codigosKg[$id] ?? null,
            'codigo_bd_texto'  => $codigoBd,
            'etiqueta_seccion' => $etiquetasSeccion[$id] ?? null,
            'signo_cascada'    => $signoCascada,
            'signo_rubro'      => $signoRubro,
        ];
    }

    /**
     * Calcula el renglón especial "Rto" (Rendimiento EFE):
     * - % Rto (en columna L/K) = Vol E.F.E. (Rubro 8) / Vol Sub-Total Ventas (Rubro 101)
     * - $ Rto por punto (en columna $) = $ E.F.E. (Rubro 8) / (% Rto * 100)
     */
    private function construirRenglonRto(array $mapaPorId, int $noMesesOperados): array
    {
        $efe      = $mapaPorId[8] ?? null;
        $subVenta = $mapaPorId[101] ?? null;

        $calcRto = function (float $efePesos, float $efeVol, float $subVol): array {
            $rtoRatio = $subVol != 0.0 ? ($efeVol / $subVol) : 0.0; // ej. 0.03035335 (3.04%)
            $rtoPct   = round($rtoRatio * 100, 2);                  // ej. 3.04
            $rtoPesos = $rtoRatio != 0.0 ? round($efePesos / ($rtoRatio * 100), 2) : 0.0; // ej. 512,607.74
            return [
                'pesos'   => $rtoPesos,
                'volumen' => $rtoPct,
                'uni'     => 0.0,
            ];
        };

        $actual = $calcRto(
            $efe['actual']['pesos'] ?? 0.0,
            $efe['actual']['volumen'] ?? 0.0,
            $subVenta['actual']['volumen'] ?? 0.0
        );

        $comparado = $calcRto(
            $efe['comparado']['pesos'] ?? 0.0,
            $efe['comparado']['volumen'] ?? 0.0,
            $subVenta['comparado']['volumen'] ?? 0.0
        );

        $acumActual = $calcRto(
            $efe['acumulado_actual']['pesos'] ?? 0.0,
            $efe['acumulado_actual']['volumen'] ?? 0.0,
            $subVenta['acumulado_actual']['volumen'] ?? 0.0
        );

        $acumComp = $calcRto(
            $efe['acumulado_comparado']['pesos'] ?? 0.0,
            $efe['acumulado_comparado']['volumen'] ?? 0.0,
            $subVenta['acumulado_comparado']['volumen'] ?? 0.0
        );

        $difPesos = round($actual['pesos'] - $comparado['pesos'], 2);
        $difVol   = round($actual['volumen'] - $comparado['volumen'], 2);

        return [
            'rubro_id'              => 901,
            'codigo_bd_excel'       => null,
            'codigo_kg_excel'       => null,
            'codigo_bd_texto'       => 'Rto',
            'etiqueta_seccion'      => null,
            'signo_cascada'         => null,
            'signo_rubro'           => null,
            'clave'                 => 'INDICADOR_RTO',
            'nombre'                => '',
            'seccion'               => 'VENTAS',
            'tipo_renglon'          => 'INDICADOR_ESPECIAL',
            'signo'                 => '',
            'maneja_volumen'        => true,
            'es_porcentaje_volumen' => true,
            'denominador_uni'       => 'NINGUNO',
            'orden_visual'          => 85,
            'actual'                => $actual,
            'comparado'             => $comparado,
            'diferencia'            => [
                'pesos'              => $difPesos,
                'volumen'            => $difVol,
                'uni'                => 0.0,
                'porcentaje_pesos'   => $comparado['pesos'] != 0.0 ? round(($difPesos / abs($comparado['pesos'])) * 100, 2) : 0.0,
                'porcentaje_volumen' => $difVol,
            ],
            'acumulado_actual'      => $acumActual,
            'acumulado_comparado'   => $acumComp,
            'promedio_acumulado'    => [
                'pesos'   => $noMesesOperados > 0 ? round($acumActual['pesos'] / $noMesesOperados, 2) : 0.0,
                'volumen' => $acumActual['volumen'],
                'uni'     => 0.0,
            ],
        ];
    }

    /**
     * Calcula el renglón especial "Efic" (Eficiencia Volumétrica de Gas):
     * - % Efic (en columna L/K) = (Vol Total Ingresos [102] - Vol Total Costo [103]) / Vol Sub-Total Ventas [101]
     * - $ Efic (en columna $) = % Efic * $ Sub-Total Ventas [101]
     */
    private function construirRenglonEfic(array $mapaPorId, int $noMesesOperados): array
    {
        $subVenta = $mapaPorId[101] ?? null;
        $totIng   = $mapaPorId[102] ?? null;
        $totCosto = $mapaPorId[103] ?? null;

        $calcEfic = function (float $subPesos, float $subVol, float $ingVol, float $costoVol): array {
            $eficRatio = $subVol != 0.0 ? (($ingVol - $costoVol) / $subVol) : 0.0; // ej. -0.02470576 (-2.47%)
            $eficPct   = round($eficRatio * 100, 2);                                // ej. -2.47
            $eficPesos = round($eficRatio * $subPesos, 2);                          // ej. -1,093,825.25
            return [
                'pesos'   => $eficPesos,
                'volumen' => $eficPct,
                'uni'     => 0.0,
            ];
        };

        $actual = $calcEfic(
            $subVenta['actual']['pesos'] ?? 0.0,
            $subVenta['actual']['volumen'] ?? 0.0,
            $totIng['actual']['volumen'] ?? 0.0,
            $totCosto['actual']['volumen'] ?? 0.0
        );

        $comparado = $calcEfic(
            $subVenta['comparado']['pesos'] ?? 0.0,
            $subVenta['comparado']['volumen'] ?? 0.0,
            $totIng['comparado']['volumen'] ?? 0.0,
            $totCosto['comparado']['volumen'] ?? 0.0
        );

        $acumActual = $calcEfic(
            $subVenta['acumulado_actual']['pesos'] ?? 0.0,
            $subVenta['acumulado_actual']['volumen'] ?? 0.0,
            $totIng['acumulado_actual']['volumen'] ?? 0.0,
            $totCosto['acumulado_actual']['volumen'] ?? 0.0
        );

        $acumComp = $calcEfic(
            $subVenta['acumulado_comparado']['pesos'] ?? 0.0,
            $subVenta['acumulado_comparado']['volumen'] ?? 0.0,
            $totIng['acumulado_comparado']['volumen'] ?? 0.0,
            $totCosto['acumulado_comparado']['volumen'] ?? 0.0
        );

        $difPesos = round($actual['pesos'] - $comparado['pesos'], 2);
        $difVol   = round($actual['volumen'] - $comparado['volumen'], 2);

        return [
            'rubro_id'              => 902,
            'codigo_bd_excel'       => null,
            'codigo_kg_excel'       => null,
            'codigo_bd_texto'       => 'Efic',
            'etiqueta_seccion'      => null,
            'signo_cascada'         => null,
            'signo_rubro'           => null,
            'clave'                 => 'INDICADOR_EFIC',
            'nombre'                => '',
            'seccion'               => 'COSTO',
            'tipo_renglon'          => 'INDICADOR_ESPECIAL',
            'signo'                 => '',
            'maneja_volumen'        => true,
            'es_porcentaje_volumen' => true,
            'denominador_uni'       => 'NINGUNO',
            'orden_visual'          => 195,
            'actual'                => $actual,
            'comparado'             => $comparado,
            'diferencia'            => [
                'pesos'              => $difPesos,
                'volumen'            => $difVol,
                'uni'                => 0.0,
                'porcentaje_pesos'   => $comparado['pesos'] != 0.0 ? round(($difPesos / abs($comparado['pesos'])) * 100, 2) : 0.0,
                'porcentaje_volumen' => $difVol,
            ],
            'acumulado_actual'      => $acumActual,
            'acumulado_comparado'   => $acumComp,
            'promedio_acumulado'    => [
                'pesos'   => $noMesesOperados > 0 ? round($acumActual['pesos'] / $noMesesOperados, 2) : 0.0,
                'volumen' => $acumActual['volumen'],
                'uni'     => 0.0,
            ],
        ];
    }

    /**
     * 3. COMPARATIVOS EJECUTIVOS: Pestaña "UBO MES vs MES" (MES ACTUAL vs MES ANTERIOR, AÑO ANTERIOR o ACUMULADO/PROMEDIO).
     * Respeta al 100% la estructura, orden de renglones, columnas y fórmulas de la hoja "UBO MES vs MES" del Excel.
     */
    public function obtenerComparativoPlanta(
        int $unidadOperativaId,
        int $anioActual,
        int $mesActual,
        string $tipo = 'MES_ANTERIOR',
        bool $forzarRecalculo = false
    ): array {
        $planta = UnidadOperativa::with('empresa')->findOrFail($unidadOperativaId);

        if ($tipo === 'ANIO_ANTERIOR') {
            $anioComp = $anioActual - 1;
            $mesComp  = $mesActual;
        } else {
            $anioComp = $mesActual === 1 ? $anioActual - 1 : $anioActual;
            $mesComp  = $mesActual === 1 ? 12 : $mesActual - 1;
        }

        // Asegurar que el snapshot esté calculado si existen periodos o si se solicitó recálculo
        $existeSnapActual = $this->db()->table('ubo_snapshot_mensual')
            ->where('unidad_operativa_id', $unidadOperativaId)
            ->where('anio', $anioActual)
            ->where('mes', $mesActual)
            ->exists();

        if ($forzarRecalculo || !$existeSnapActual) {
            app(UboCalculatorService::class)->recalcularDesdeMes($unidadOperativaId, $anioActual, 1);
        }

        $existeSnapComp = $this->db()->table('ubo_snapshot_mensual')
            ->where('unidad_operativa_id', $unidadOperativaId)
            ->where('anio', $anioComp)
            ->where('mes', $mesComp)
            ->exists();

        if (($forzarRecalculo || !$existeSnapComp) && $anioComp !== $anioActual) {
            app(UboCalculatorService::class)->recalcularDesdeMes($unidadOperativaId, $anioComp, 1);
        }

        $todosRubros = CatRubroUbo::where('giro_id', $planta->giro_id)->orderBy('orden_visual')->get();
        $rubrosOrdenados = $this->ordenarRubrosFormatoExcel($todosRubros);

        $actual = $this->db()->table('ubo_snapshot_mensual')
            ->where('unidad_operativa_id', $unidadOperativaId)
            ->where('anio', $anioActual)
            ->where('mes', $mesActual)
            ->get()
            ->keyBy('rubro_id');

        $comparado = $this->db()->table('ubo_snapshot_mensual')
            ->where('unidad_operativa_id', $unidadOperativaId)
            ->where('anio', $anioComp)
            ->where('mes', $mesComp)
            ->get()
            ->keyBy('rubro_id');

        // Número de meses con operación en el año hasta $mesActual (para el bloque PROMEDIO en UBO MES vs ACUMULADO)
        $noMesesOperados = (int) $this->db()->table('ubo_snapshot_mensual')
            ->where('unidad_operativa_id', $unidadOperativaId)
            ->where('anio', $anioActual)
            ->where('mes', '<=', $mesActual)
            ->where('rubro_id', 101)
            ->where(function ($q) {
                $q->where('mes_pesos', '!=', 0)->orWhere('mes_volumen', '!=', 0);
            })
            ->count();

        if ($noMesesOperados <= 0) {
            $noMesesOperados = $mesActual;
        }

        $periodoActualModel = \Modules\Ubos\Models\PeriodoMensual::where('unidad_operativa_id', $unidadOperativaId)
            ->where('anio', $anioActual)
            ->where('mes', $mesActual)
            ->first();

        $periodoCompModel = \Modules\Ubos\Models\PeriodoMensual::where('unidad_operativa_id', $unidadOperativaId)
            ->where('anio', $anioComp)
            ->where('mes', $mesComp)
            ->first();

        // Primero construir mapa base de todos los rubros (incluyendo 44 para encabezado_dias)
        $mapaPorId = [];
        foreach ($todosRubros as $rubro) {
            $a = $actual->get($rubro->id);
            $b = $comparado->get($rubro->id);

            $aPesos = $a ? round((float) $a->mes_pesos, 2) : 0.0;
            $aVol   = $a ? round((float) $a->mes_volumen, 2) : 0.0;
            $aUni   = $a ? round((float) $a->mes_uni, 4) : 0.0;

            $aAcumPesos = $a ? round((float) $a->acum_pesos, 2) : 0.0;
            $aAcumVol   = $a ? round((float) $a->acum_volumen, 2) : 0.0;
            $aAcumUni   = $a ? round((float) $a->acum_uni, 4) : 0.0;

            $bPesos = $b ? round((float) $b->mes_pesos, 2) : 0.0;
            $bVol   = $b ? round((float) $b->mes_volumen, 2) : 0.0;
            $bUni   = $b ? round((float) $b->mes_uni, 4) : 0.0;

            $bAcumPesos = $b ? round((float) $b->acum_pesos, 2) : 0.0;
            $bAcumVol   = $b ? round((float) $b->acum_volumen, 2) : 0.0;
            $bAcumUni   = $b ? round((float) $b->acum_uni, 4) : 0.0;

            $difPesos = round($aPesos - $bPesos, 2);
            $difVol   = round($aVol - $bVol, 2);
            $difUni   = round($aUni - $bUni, 4);

            $pctPesos = $bPesos != 0.0 ? round(($difPesos / abs($bPesos)) * 100, 2) : 0.0;
            $pctVol   = $bVol != 0.0 ? round(($difVol / abs($bVol)) * 100, 2) : 0.0;

            $metaExcel = $this->enriquecerMetadatosExcel($rubro);

            $mapaPorId[$rubro->id] = [
                'rubro_id'              => $rubro->id,
                'codigo_bd_excel'       => $rubro->codigo_bd_excel,
                'codigo_kg_excel'       => $metaExcel['codigo_kg_excel'],
                'codigo_bd_texto'       => $metaExcel['codigo_bd_texto'],
                'etiqueta_seccion'      => $metaExcel['etiqueta_seccion'],
                'signo_cascada'         => $metaExcel['signo_cascada'],
                'signo_rubro'           => $metaExcel['signo_rubro'],
                'clave'                 => $rubro->clave,
                'nombre'                => $rubro->nombre,
                'seccion'               => $rubro->seccion,
                'tipo_renglon'          => $rubro->tipo_renglon,
                'signo'                 => $rubro->signo,
                'maneja_volumen'        => (bool) $rubro->maneja_volumen,
                'es_porcentaje_volumen' => false,
                'denominador_uni'       => $rubro->denominador_uni,
                'orden_visual'          => $rubro->orden_visual,
                'actual'                => ['pesos' => $aPesos, 'volumen' => $aVol, 'uni' => $aUni],
                'comparado'             => ['pesos' => $bPesos, 'volumen' => $bVol, 'uni' => $bUni],
                'diferencia'            => [
                    'pesos'              => $difPesos,
                    'volumen'            => $difVol,
                    'uni'                => $difUni,
                    'porcentaje_pesos'   => $pctPesos,
                    'porcentaje_volumen' => $pctVol,
                ],
                'acumulado_actual'      => ['pesos' => $aAcumPesos, 'volumen' => $aAcumVol, 'uni' => $aAcumUni],
                'acumulado_comparado'   => ['pesos' => $bAcumPesos, 'volumen' => $bAcumVol, 'uni' => $bAcumUni],
                'promedio_acumulado'    => [
                    'pesos'   => $noMesesOperados > 0 ? round($aAcumPesos / $noMesesOperados, 2) : 0.0,
                    'volumen' => $noMesesOperados > 0 ? round($aAcumVol / $noMesesOperados, 2) : 0.0,
                    'uni'     => $aAcumUni,
                ],
            ];
        }

        // Construir la lista final de renglones en el orden exacto de "UBO MES vs MES",
        // insertando los renglones especiales "Rto" (después de 101) y "Efic" (después de 103).
        $renglonRto  = $this->construirRenglonRto($mapaPorId, $noMesesOperados);
        $renglonEfic = $this->construirRenglonEfic($mapaPorId, $noMesesOperados);

        $renglones = [];
        foreach ($rubrosOrdenados as $rubro) {
            $fila = $mapaPorId[$rubro->id] ?? null;
            if (!$fila) {
                continue;
            }
            $renglones[] = $fila;

            if ((int) $rubro->id === 101) {
                $renglones[] = $renglonRto;
            } elseif ((int) $rubro->id === 103) {
                $renglones[] = $renglonEfic;
            }
        }

        // Encabezado superior (Fila 44.0 del Excel: Días del Mes | LTS/KGS por Día | Vol por Día)
        $filaDias = $mapaPorId[44] ?? null;
        $diasActual    = $filaDias['actual']['pesos'] ?? (float) ($periodoActualModel?->dias_habiles ?? 26);
        $volDiaActual  = $filaDias['actual']['uni'] ?? 0.0;
        $diasComp      = $filaDias['comparado']['pesos'] ?? (float) ($periodoCompModel?->dias_habiles ?? 26);
        $volDiaComp    = $filaDias['comparado']['uni'] ?? 0.0;
        $diasAcum      = $filaDias['acumulado_actual']['pesos'] ?? 0.0;
        $volDiaAcum    = $filaDias['acumulado_actual']['uni'] ?? 0.0;

        $etiquetaUnidadDia = strtoupper($planta->unidad_medida ?? 'LT') === 'KG' ? 'KGS por Día' : 'LTS por Día';

        $encabezadoDias = [
            'codigo_bd_texto'     => '44.0',
            'etiqueta_unidad_dia' => $etiquetaUnidadDia,
            'no_meses_operados'   => $noMesesOperados,
            'actual'              => [
                'dias'        => $diasActual,
                'vol_por_dia' => $volDiaActual,
            ],
            'comparado'           => [
                'dias'        => $diasComp,
                'vol_por_dia' => $volDiaComp,
            ],
            'diferencia'          => [
                'dias'        => round($diasActual - $diasComp, 1),
                'vol_por_dia' => round($volDiaActual - $volDiaComp, 2),
            ],
            'acumulado'           => [
                'dias'        => $diasAcum,
                'vol_por_dia' => $volDiaAcum,
            ],
        ];

        return [
            'planta'            => $planta,
            'periodo_actual'    => [
                'id'           => $periodoActualModel?->id,
                'anio'         => $anioActual,
                'mes'          => $mesActual,
                'estatus'      => $periodoActualModel?->estatus ?? 'ABIERTO',
                'calculado_at' => $periodoActualModel?->calculado_at?->toIso8601String(),
            ],
            'periodo_comparado' => [
                'id'      => $periodoCompModel?->id,
                'anio'    => $anioComp,
                'mes'     => $mesComp,
                'tipo'    => $tipo,
                'estatus' => $periodoCompModel?->estatus ?? 'ABIERTO',
            ],
            'encabezado_dias'   => $encabezadoDias,
            'kpis_resumen'      => [
                'dias_mes'        => $filaDias,
                'subtotal_ventas' => $mapaPorId[101] ?? null,
                'rto'             => $renglonRto,
                'total_ingresos'  => $mapaPorId[102] ?? null,
                'total_costo'     => $mapaPorId[103] ?? null,
                'efic'            => $renglonEfic,
                'utilidad_bruta'  => $mapaPorId[104] ?? null,
                'total_gastos'    => $mapaPorId[105] ?? null,
                'ubo'             => $mapaPorId[106] ?? null,
                'ubo_neto'        => $mapaPorId[107] ?? null,
                'uno'             => $mapaPorId[108] ?? null,
                'neto_contable'   => $mapaPorId[111] ?? null,
            ],
            'renglones'         => $renglones,
        ];
    }

    /**
     * 4. DRILL-DOWN (AUDITORÍA Y DESGLOSE DE CUALQUIER RUBRO UBO):
     * Cuando el usuario da clic en una celda del reporte (ej. "Serv. de Terceros" = $672,509.86 en Septiembre),
     * devuelve las cuentas de la cédula, sus columnas y las subcuentas de último nivel de la Balanza.
     */
    public function obtenerDrillDownRubro(int $unidadOperativaId, int $anio, int $mes, int $rubroId): array
    {
        $planta  = UnidadOperativa::with('empresa')->findOrFail($unidadOperativaId);
        $rubro   = CatRubroUbo::findOrFail($rubroId);
        $periodo = \Modules\Ubos\Models\PeriodoMensual::firstOrCreate(
            [
                'unidad_operativa_id' => $unidadOperativaId,
                'anio'                => $anio,
                'mes'                 => $mes,
            ],
            [
                'giro_id'              => $planta->giro_id ?? 1,
                'dias_habiles'         => 26,
                'precio_publico_c_iva' => 0,
                'estatus'              => 'ABIERTO',
            ]
        );

        $snapshot = $this->db()->table('ubo_snapshot_mensual')
            ->where('periodo_id', $periodo->id)
            ->where('rubro_id', $rubroId)
            ->first();

        // Caso V: Ventas de Gas LP e Intercompañías (Rubros 2..9)
        if (in_array($rubroId, range(2, 9), true)) {
            $queryVentas = $this->db()->table('cedula_ventas_detalle as v')
                ->join('cat_rubros_ubo as r', 'r.id', '=', 'v.rubro_ubo_id')
                ->where('v.periodo_id', $periodo->id);

            if ($rubroId === 8) {
                $queryVentas->where('v.es_efe', true);
            } else {
                $queryVentas->where('v.rubro_ubo_id', $rubroId)->where('v.es_efe', false);
            }

            $ventasRows = $queryVentas->select([
                'v.id',
                'v.rubro_ubo_id',
                'r.nombre as canal_nombre',
                'v.es_efe',
                'v.importe_pesos',
                'v.volumen_kg_lt',
                'v.unitario_pesos',
            ])->get();

            return [
                'tipo_drilldown' => 'CEDULA_VENTAS_DETALLE',
                'planta'         => $planta->nombre,
                'periodo'        => "{$anio}-" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT),
                'rubro'          => $rubro,
                'resumen_celda'  => $snapshot,
                'totales_cedula' => [
                    'suma_pesos'   => round((float) $ventasRows->sum('importe_pesos'), 2),
                    'suma_volumen' => round((float) $ventasRows->sum('volumen_kg_lt'), 2),
                ],
                'renglones'      => $ventasRows,
            ];
        }

        // Caso Costo / Inventario (Rubros 12, 14, 15, 16, 17)
        if (in_array($rubroId, [12, 14, 15, 16, 17], true)) {
            $costo = \Modules\Ubos\Models\CedulaCostoInventario::find($periodo->id);
            $itemsCosto = [];
            if ($costo) {
                $mapaCosto = [
                    12 => ['concepto' => 'Inventario Inicial (Cta 114 Saldo Inicial)', 'pesos' => (float) $costo->inv_inicial_pesos, 'volumen' => (float) $costo->inv_inicial_vol],
                    14 => ['concepto' => 'Estrategias T (Costo)', 'pesos' => (float) $costo->estrategias_t_pesos, 'volumen' => (float) $costo->estrategias_t_vol],
                    15 => ['concepto' => 'Bonificación Invalle / Notas de Crédito y Desctos Cta 706', 'pesos' => (float) $costo->bonificacion_invalle_pesos + (float) $costo->descuentos_compra_pesos, 'volumen' => (float) $costo->bonificacion_invalle_vol],
                    16 => ['concepto' => 'Autoconsumo Gas L.P. (Cta 0806-0003-0001-0001)', 'pesos' => (float) $costo->autoconsumo_pesos, 'volumen' => (float) $costo->autoconsumo_vol],
                    17 => ['concepto' => 'Inventario Final (Cta 114 Saldo Final)', 'pesos' => (float) $costo->inv_final_pesos, 'volumen' => (float) $costo->inv_final_vol],
                ];
                if (isset($mapaCosto[$rubroId])) {
                    $rowC = $mapaCosto[$rubroId];
                    $itemsCosto[] = [
                        'concepto'      => $rowC['concepto'],
                        'importe_pesos' => round($rowC['pesos'], 2),
                        'volumen_kg_lt' => round($rowC['volumen'], 2),
                        'unitario'      => $rowC['volumen'] != 0 ? round($rowC['pesos'] / $rowC['volumen'], 4) : 0.0,
                    ];
                }
            }

            return [
                'tipo_drilldown' => 'CEDULA_COSTO_INVENTARIO',
                'planta'         => $planta->nombre,
                'periodo'        => "{$anio}-" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT),
                'rubro'          => $rubro,
                'resumen_celda'  => $snapshot,
                'totales_cedula' => [
                    'suma_pesos'   => round(collect($itemsCosto)->sum('importe_pesos'), 2),
                    'suma_volumen' => round(collect($itemsCosto)->sum('volumen_kg_lt'), 2),
                ],
                'renglones'      => $itemsCosto,
            ];
        }

        // Caso A: Gastos Operativos (Rubros 18..27) y Post-UBO (Rubros 30..34) -> Cédula de 6 columnas + Auxiliares de Balanza
        if (in_array($rubroId, array_merge(range(18, 27), range(30, 34)), true)) {
            $conceptos = $this->db()->table('cat_conceptos_cedula as c')
                ->leftJoin('cedula_gastos_conciliacion as g', function ($join) use ($periodo) {
                    $join->on('g.concepto_id', '=', 'c.id')
                         ->where('g.periodo_id', '=', $periodo->id);
                })
                ->where('c.giro_id', $planta->giro_id)
                ->where('c.rubro_ubo_id', $rubroId)
                ->orderBy('c.orden_visual')
                ->select([
                    'c.id as concepto_id',
                    'c.codigo_cuenta',
                    'c.nombre as concepto_nombre',
                    DB::raw('COALESCE(g.importe_contable, 0) as importe_contable'),
                    DB::raw('COALESCE(g.ajuste_gastos, 0) as ajuste_gastos'),
                    DB::raw('COALESCE(g.conciliable_ubo, 0) as conciliable_ubo'),
                    DB::raw('COALESCE(g.planeacion_contra, 0) as planeacion_contra'),
                    DB::raw('COALESCE(g.importe_rt, 0) as importe_rt'),
                    DB::raw('COALESCE(g.total_ubo, 0) as total_ubo'),
                ])
                ->get();

            // Buscar también subcuentas hijas en la Balanza (ej. 0806-0001-0001-0001 Sueldo Sindicalizado)
            $balanzaHijas = $this->db()->table('balanza_movimientos')
                ->where('periodo_id', $periodo->id)
                ->where('cuenta_contable', 'like', '080%')
                ->orderBy('cuenta_contable')
                ->get();

            $desglose = $conceptos->map(function ($item) use ($balanzaHijas) {
                $subcuentas = [];
                if ($item->codigo_cuenta) {
                    $prefijo = $item->codigo_cuenta . '-';
                    $subcuentas = $balanzaHijas->filter(fn ($b) => str_starts_with($b->cuenta_contable, $prefijo))
                        ->values()
                        ->map(fn ($b) => [
                            'cuenta_contable' => $b->cuenta_contable,
                            'descripcion'     => $b->descripcion,
                            'cargos'          => (float) $b->cargos,
                            'abonos'          => (float) $b->abonos,
                            'neto_mes'        => round((float) $b->cargos - (float) $b->abonos, 2),
                        ]);
                }

                return [
                    'concepto_id'       => $item->concepto_id,
                    'codigo_cuenta'     => $item->codigo_cuenta,
                    'concepto_nombre'   => $item->concepto_nombre,
                    'importe_contable'  => (float) $item->importe_contable,
                    'ajuste_gastos'     => (float) $item->ajuste_gastos,
                    'conciliable_ubo'   => (float) $item->conciliable_ubo,
                    'planeacion_contra' => (float) $item->planeacion_contra,
                    'importe_rt'        => (float) $item->importe_rt,
                    'total_ubo'         => (float) $item->total_ubo,
                    'formula_aplicada'  => 'Contable + Ajuste - Conciliable - Planeación + RT',
                    'subcuentas_balanza'=> $subcuentas,
                ];
            });

            return [
                'tipo_drilldown' => 'CEDULA_GASTOS_6_COLUMNAS',
                'planta'         => $planta->nombre,
                'periodo'        => "{$anio}-" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT),
                'rubro'          => $rubro,
                'resumen_celda'  => $snapshot,
                'totales_cedula' => [
                    'suma_contable'          => round($desglose->sum('importe_contable'), 2),
                    'suma_ajuste_gastos'     => round($desglose->sum('ajuste_gastos'), 2),
                    'suma_conciliable_ubo'   => round($desglose->sum('conciliable_ubo'), 2),
                    'suma_planeacion_contra' => round($desglose->sum('planeacion_contra'), 2),
                    'suma_importe_rt'        => round($desglose->sum('importe_rt'), 2),
                    'gran_total_ubo'         => round($desglose->sum('total_ubo'), 2),
                ],
                'renglones'      => $desglose,
            ];
        }

        // Caso B: Compras de Gas (Rubro 13 o Rubros de Proveedor 45..50) -> Desglose de Embarques y Tránsito
        if ($rubroId === 13 || ($rubroId >= 45 && $rubroId <= 50)) {
            $query = $this->db()->table('compras_embarques as ce')
                ->leftJoin('cat_proveedores_gas as p', 'p.id', '=', 'ce.proveedor_id')
                ->where('ce.periodo_id', $periodo->id);

            if ($rubroId >= 45 && $rubroId <= 50) {
                $query->where('p.rubro_ubo_id', $rubroId);
            }

            $embarques = $query->select([
                'ce.id',
                'ce.seccion',
                'p.nombre as proveedor',
                'ce.descripcion',
                'ce.folio_embarque',
                'ce.precio_unitario',
                'ce.flete',
                'ce.total_pv',
                'ce.volumen_kg_lt',
                'ce.importe_pesos',
            ])->get();

            return [
                'tipo_drilldown' => 'CEDULA_COMPRAS_EMBARQUES',
                'planta'         => $planta->nombre,
                'periodo'        => "{$anio}-" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT),
                'rubro'          => $rubro,
                'resumen_celda'  => $snapshot,
                'totales_cedula' => [
                    'suma_volumen' => round($embarques->sum('volumen_kg_lt'), 2),
                    'suma_pesos'   => round($embarques->sum('importe_pesos'), 2),
                ],
                'renglones'      => $embarques,
            ];
        }

        // Caso Especial DB 39: Toma el valor capturado en "TOTAL GASTOS RT" de la cabecera de C-Gastos
        if ($rubroId === 39) {
            $montoCapturado = round((float) ($periodo->total_gastos_rt_efe ?? 0.0), 2);
            $renglones39 = [
                [
                    'concepto_id'      => 39,
                    'cedula'           => 'CEDULA_GASTOS_CABECERA',
                    'codigo_cuenta'    => null,
                    'concepto_nombre'  => 'TOTAL GASTOS "RT" (Cabecera Cédula de Gastos)',
                    'importe_contable' => $montoCapturado,
                    'ajuste_otros'     => 0.0,
                    'planeacion_favor' => 0.0,
                    'importe_neto'     => $montoCapturado,
                ],
            ];
            return [
                'tipo_drilldown' => 'CEDULA_OTROS_RUBROS',
                'planta'         => $planta->nombre,
                'periodo'        => "{$anio}-" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT),
                'rubro'          => $rubro,
                'resumen_celda'  => $snapshot,
                'totales_cedula' => [
                    'suma_contable'         => $montoCapturado,
                    'suma_planeacion_favor' => 0.0,
                    'gran_total_neto'       => $montoCapturado,
                ],
                'renglones'      => $renglones39,
            ];
        }

        // Caso C: Otros Ingresos, RT (Egresos/Ingresos EFE), Impuestos y Planeación (Rubros 10, 11, 28, 29, 35, 36, 40, 41)
        $otros = $this->db()->table('cat_conceptos_cedula as c')
            ->leftJoin('cedula_otros_rubros as o', function ($join) use ($periodo) {
                $join->on('o.concepto_id', '=', 'c.id')
                     ->where('o.periodo_id', '=', $periodo->id);
            })
            ->where('c.giro_id', $planta->giro_id)
            ->where('c.rubro_ubo_id', $rubroId)
            ->orderBy('c.orden_visual')
            ->select([
                'c.id as concepto_id',
                'c.cedula',
                'c.codigo_cuenta',
                'c.nombre as concepto_nombre',
                DB::raw('COALESCE(o.importe_contable, 0) as importe_contable'),
                DB::raw('COALESCE(o.ajuste_otros, 0) as ajuste_otros'),
                DB::raw('COALESCE(o.planeacion_favor, 0) as planeacion_favor'),
                DB::raw('COALESCE(o.importe_neto, 0) as importe_neto'),
            ])
            ->get();

        return [
            'tipo_drilldown' => 'CEDULA_OTROS_RUBROS',
            'planta'         => $planta->nombre,
            'periodo'        => "{$anio}-" . str_pad((string) $mes, 2, '0', STR_PAD_LEFT),
            'rubro'          => $rubro,
            'resumen_celda'  => $snapshot,
            'totales_cedula' => [
                'suma_contable'         => round($otros->sum('importe_contable'), 2),
                'suma_planeacion_favor' => round($otros->sum('planeacion_favor'), 2),
                'gran_total_neto'       => round($otros->sum('importe_neto'), 2),
            ],
            'renglones'      => $otros,
        ];
    }

    /**
     * 5. DASHBOARD DE DIRECCIÓN (OPERATIVO Y ADMINISTRATIVO):
     * Entrega los 6 KPIs principales (Ventas $, Ventas Litros, UB, Gastos, UBO, UNO),
     * la tendencia de 12 meses, el comparativo de las 14 plantas y las vistas
     * específicas para el Director Operativo y el Director Administrativo.
     */
    public function obtenerDashboardDireccion(
        int $giroId,
        int $anio,
        int $mes,
        ?int $unidadOperativaId = null,
        string $tipoComparativo = 'MES_ANTERIOR'
    ): array {
        if ($tipoComparativo === 'ANIO_ANTERIOR') {
            $anioComp = $anio - 1;
            $mesComp  = $mes;
        } else {
            $anioComp = $mes === 1 ? $anio - 1 : $anio;
            $mesComp  = $mes === 1 ? 12 : $mes - 1;
        }

        $plantas = UnidadOperativa::with('empresa')
            ->where('giro_id', $giroId)
            ->where('activo', true)
            ->orderBy('orden_consolidado')
            ->get();

        $plantaActiva = $unidadOperativaId
            ? $plantas->firstWhere('id', $unidadOperativaId)
            : null;

        $plantaIdsFiltro = $plantaActiva
            ? [$plantaActiva->id]
            : $plantas->pluck('id')->all();

        $unidadMedida = $plantaActiva
            ? ($plantaActiva->unidad_medida ?? 'LT')
            : ($plantas->first()?->unidad_medida ?? 'LT');

        $rubros = CatRubroUbo::where('giro_id', $giroId)
            ->orderBy('orden_visual')
            ->get()
            ->keyBy('id');

        // Consultar snapshots del periodo actual (para todas las plantas activas del giro, así armamos el ranking y el filtro)
        $snapActualAll = $this->db()->table('ubo_snapshot_mensual')
            ->where('giro_id', $giroId)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->get();

        $snapCompAll = $this->db()->table('ubo_snapshot_mensual')
            ->where('giro_id', $giroId)
            ->where('anio', $anioComp)
            ->where('mes', $mesComp)
            ->get();

        $snapActualScope = $snapActualAll->whereIn('unidad_operativa_id', $plantaIdsFiltro)->groupBy('rubro_id');
        $snapCompScope   = $snapCompAll->whereIn('unidad_operativa_id', $plantaIdsFiltro)->groupBy('rubro_id');

        // Volúmenes base para cálculo de unitarios ($/L o $/KG) en alcance seleccionado
        $volVentasMesAct  = (float) ($snapActualScope->get(101)?->sum('mes_volumen') ?? 0.0);
        $volVentasAcumAct = (float) ($snapActualScope->get(101)?->sum('acum_volumen') ?? 0.0);
        $volVentasMesComp  = (float) ($snapCompScope->get(101)?->sum('mes_volumen') ?? 0.0);
        $volVentasAcumComp = (float) ($snapCompScope->get(101)?->sum('acum_volumen') ?? 0.0);

        $buildMetricaRubro = function (int $rubroId) use (
            $rubros,
            $snapActualScope,
            $snapCompScope,
            $volVentasMesAct,
            $volVentasAcumAct,
            $volVentasMesComp,
            $volVentasAcumComp
        ): array {
            $rubro = $rubros->get($rubroId);
            $denom = $rubro?->denominador_uni ?? 'SUBTOTAL_VENTAS_VOL';

            $rowsAct  = $snapActualScope->get($rubroId, collect());
            $rowsComp = $snapCompScope->get($rubroId, collect());

            $mesPesosAct  = round((float) $rowsAct->sum('mes_pesos'), 2);
            $mesVolAct    = round((float) $rowsAct->sum('mes_volumen'), 2);
            $acumPesosAct = round((float) $rowsAct->sum('acum_pesos'), 2);
            $acumVolAct   = round((float) $rowsAct->sum('acum_volumen'), 2);

            $mesPesosComp  = round((float) $rowsComp->sum('mes_pesos'), 2);
            $mesVolComp    = round((float) $rowsComp->sum('mes_volumen'), 2);
            $acumPesosComp = round((float) $rowsComp->sum('acum_pesos'), 2);
            $acumVolComp   = round((float) $rowsComp->sum('acum_volumen'), 2);

            $calcUni = function (float $pesos, float $volPropio, float $volSubtotal) use ($denom): float {
                return match ($denom) {
                    'VOLUMEN_PROPIO'      => $volPropio != 0.0 ? round($pesos / $volPropio, 4) : 0.0,
                    'SUBTOTAL_VENTAS_VOL' => $volSubtotal != 0.0 ? round($pesos / $volSubtotal, 4) : 0.0,
                    default               => 0.0,
                };
            };

            $mesUniAct   = $calcUni($mesPesosAct, $mesVolAct, $volVentasMesAct);
            $acumUniAct  = $calcUni($acumPesosAct, $acumVolAct, $volVentasAcumAct);
            $mesUniComp  = $calcUni($mesPesosComp, $mesVolComp, $volVentasMesComp);
            $acumUniComp = $calcUni($acumPesosComp, $acumVolComp, $volVentasAcumComp);

            $difMesPesos  = round($mesPesosAct - $mesPesosComp, 2);
            $difMesVol    = round($mesVolAct - $mesVolComp, 2);
            $difMesUni    = round($mesUniAct - $mesUniComp, 4);
            $pctMesPesos  = $mesPesosComp != 0.0 ? round(($difMesPesos / abs($mesPesosComp)) * 100, 2) : 0.0;
            $pctMesVol    = $mesVolComp != 0.0 ? round(($difMesVol / abs($mesVolComp)) * 100, 2) : 0.0;

            $difAcumPesos = round($acumPesosAct - $acumPesosComp, 2);
            $difAcumVol   = round($acumVolAct - $acumVolComp, 2);
            $difAcumUni   = round($acumUniAct - $acumUniComp, 4);
            $pctAcumPesos = $acumPesosComp != 0.0 ? round(($difAcumPesos / abs($acumPesosComp)) * 100, 2) : 0.0;
            $pctAcumVol   = $acumVolComp != 0.0 ? round(($difAcumVol / abs($acumVolComp)) * 100, 2) : 0.0;

            return [
                'rubro_id' => $rubroId,
                'clave'    => $rubro?->clave ?? '',
                'nombre'   => $rubro?->nombre ?? '',
                'seccion'  => $rubro?->seccion ?? '',
                'signo'    => $rubro?->signo ?? '+',
                'mes'      => [
                    'actual_pesos'    => $mesPesosAct,
                    'actual_volumen'  => $mesVolAct,
                    'actual_uni'      => $mesUniAct,
                    'comp_pesos'      => $mesPesosComp,
                    'comp_volumen'    => $mesVolComp,
                    'comp_uni'        => $mesUniComp,
                    'dif_pesos'       => $difMesPesos,
                    'dif_volumen'     => $difMesVol,
                    'dif_uni'         => $difMesUni,
                    'pct_pesos'       => $pctMesPesos,
                    'pct_volumen'     => $pctMesVol,
                ],
                'acumulado' => [
                    'actual_pesos'    => $acumPesosAct,
                    'actual_volumen'  => $acumVolAct,
                    'actual_uni'      => $acumUniAct,
                    'comp_pesos'      => $acumPesosComp,
                    'comp_volumen'    => $acumVolComp,
                    'comp_uni'        => $acumUniComp,
                    'dif_pesos'       => $difAcumPesos,
                    'dif_volumen'     => $difAcumVol,
                    'dif_uni'         => $difAcumUni,
                    'pct_pesos'       => $pctAcumPesos,
                    'pct_volumen'     => $pctAcumVol,
                ],
            ];
        };

        // Días hábiles promedio del alcance seleccionado
        $diasRowsAct  = $snapActualScope->get(44, collect());
        $diasRowsComp = $snapCompScope->get(44, collect());
        $diasMesAct   = $diasRowsAct->count() > 0 ? round((float) $diasRowsAct->avg('mes_pesos'), 1) : 26.0;
        $diasMesComp  = $diasRowsComp->count() > 0 ? round((float) $diasRowsComp->avg('mes_pesos'), 1) : 26.0;
        $diasAcumAct  = $diasRowsAct->count() > 0 ? round((float) $diasRowsAct->avg('acum_pesos'), 1) : ($diasMesAct * $mes);
        $diasAcumComp = $diasRowsComp->count() > 0 ? round((float) $diasRowsComp->avg('acum_pesos'), 1) : ($diasMesComp * $mesComp);

        $kpiSubtotalVentas = $buildMetricaRubro(101);
        $kpiTotalIngresos  = $buildMetricaRubro(102);
        $kpiTotalCosto     = $buildMetricaRubro(103);
        $kpiUB             = $buildMetricaRubro(104);
        $kpiGastos         = $buildMetricaRubro(105);
        $kpiUBO            = $buildMetricaRubro(106);
        $kpiUBONeto        = $buildMetricaRubro(107);
        $kpiUNO            = $buildMetricaRubro(108);
        $kpiNetoContable   = $buildMetricaRubro(111);

        $ventasBaseMesPesos  = $kpiSubtotalVentas['mes']['actual_pesos'];
        $ventasBaseAcumPesos = $kpiSubtotalVentas['acumulado']['actual_pesos'];

        $pctSobreVenta = fn (float $monto, float $ventaBase): float =>
            $ventaBase != 0.0 ? round(($monto / $ventaBase) * 100, 2) : 0.0;

        // 1. LOS 6 KPIS PRINCIPALES SOLICITADOS PARA DIRECCIÓN
        $kpisPrincipales = [
            'ventas_pesos' => array_merge($kpiSubtotalVentas, [
                'etiqueta'              => 'Ventas en Pesos',
                'total_ingresos_mes'    => $kpiTotalIngresos['mes']['actual_pesos'],
                'total_ingresos_acum'   => $kpiTotalIngresos['acumulado']['actual_pesos'],
                'margen_sobre_venta_mes'=> 100.0,
                'margen_sobre_venta_acum'=> 100.0,
            ]),
            'ventas_volumen' => array_merge($kpiSubtotalVentas, [
                'etiqueta'              => "Ventas en {$unidadMedida}",
                'dias_mes_actual'       => $diasMesAct,
                'dias_acum_actual'      => $diasAcumAct,
                'promedio_diario_mes'   => $diasMesAct > 0 ? round($volVentasMesAct / $diasMesAct, 2) : 0.0,
                'promedio_diario_comp'  => $diasMesComp > 0 ? round($volVentasMesComp / $diasMesComp, 2) : 0.0,
                'promedio_diario_acum'  => $diasAcumAct > 0 ? round($volVentasAcumAct / $diasAcumAct, 2) : 0.0,
            ]),
            'ub' => array_merge($kpiUB, [
                'etiqueta'               => 'U.B. (Utilidad Bruta)',
                'margen_sobre_venta_mes' => $pctSobreVenta($kpiUB['mes']['actual_pesos'], $ventasBaseMesPesos),
                'margen_sobre_venta_acum'=> $pctSobreVenta($kpiUB['acumulado']['actual_pesos'], $ventasBaseAcumPesos),
            ]),
            'gastos' => array_merge($kpiGastos, [
                'etiqueta'               => 'Gastos Operativos',
                'margen_sobre_venta_mes' => $pctSobreVenta($kpiGastos['mes']['actual_pesos'], $ventasBaseMesPesos),
                'margen_sobre_venta_acum'=> $pctSobreVenta($kpiGastos['acumulado']['actual_pesos'], $ventasBaseAcumPesos),
            ]),
            'ubo' => array_merge($kpiUBO, [
                'etiqueta'               => 'U.B.O. (Utilidad Bruta Operativa)',
                'margen_sobre_venta_mes' => $pctSobreVenta($kpiUBO['mes']['actual_pesos'], $ventasBaseMesPesos),
                'margen_sobre_venta_acum'=> $pctSobreVenta($kpiUBO['acumulado']['actual_pesos'], $ventasBaseAcumPesos),
            ]),
            'uno' => array_merge($kpiUNO, [
                'etiqueta'               => 'U.N.O. (Utilidad Neta Operativa)',
                'margen_sobre_venta_mes' => $pctSobreVenta($kpiUNO['mes']['actual_pesos'], $ventasBaseMesPesos),
                'margen_sobre_venta_acum'=> $pctSobreVenta($kpiUNO['acumulado']['actual_pesos'], $ventasBaseAcumPesos),
            ]),
        ];

        // 2. TENDENCIA ANUAL 12 MESES (VOLUMEN VS UB / GASTOS / UBO / UNO)
        $snapAnualRows = $this->db()->table('ubo_snapshot_mensual')
            ->where('giro_id', $giroId)
            ->where('anio', $anio)
            ->whereIn('unidad_operativa_id', $plantaIdsFiltro)
            ->whereIn('rubro_id', [101, 103, 104, 105, 106, 108])
            ->get()
            ->groupBy('mes');

        $nombresMesCorto = [
            1 => 'ENE', 2 => 'FEB', 3 => 'MAR', 4 => 'ABR',
            5 => 'MAY', 6 => 'JUN', 7 => 'JUL', 8 => 'AGO',
            9 => 'SEP', 10 => 'OCT', 11 => 'NOV', 12 => 'DIC',
        ];

        $tendenciaAnual = [];
        for ($m = 1; $m <= 12; $m++) {
            $mRows = $snapAnualRows->get($m, collect())->groupBy('rubro_id');
            $vPesos = round((float) ($mRows->get(101)?->sum('mes_pesos') ?? 0.0), 2);
            $vVol   = round((float) ($mRows->get(101)?->sum('mes_volumen') ?? 0.0), 2);
            $cPesos = round((float) ($mRows->get(103)?->sum('mes_pesos') ?? 0.0), 2);
            $ubP    = round((float) ($mRows->get(104)?->sum('mes_pesos') ?? 0.0), 2);
            $gP     = round((float) ($mRows->get(105)?->sum('mes_pesos') ?? 0.0), 2);
            $uboP   = round((float) ($mRows->get(106)?->sum('mes_pesos') ?? 0.0), 2);
            $unoP   = round((float) ($mRows->get(108)?->sum('mes_pesos') ?? 0.0), 2);

            $tendenciaAnual[] = [
                'mes'            => $m,
                'mes_corto'      => $nombresMesCorto[$m],
                'ventas_pesos'   => $vPesos,
                'ventas_volumen' => $vVol,
                'ventas_uni'     => $vVol != 0.0 ? round($vPesos / $vVol, 4) : 0.0,
                'costo_pesos'    => $cPesos,
                'ub_pesos'       => $ubP,
                'ub_uni'         => $vVol != 0.0 ? round($ubP / $vVol, 4) : 0.0,
                'gastos_pesos'   => $gP,
                'gastos_uni'     => $vVol != 0.0 ? round($gP / $vVol, 4) : 0.0,
                'ubo_pesos'      => $uboP,
                'ubo_uni'        => $vVol != 0.0 ? round($uboP / $vVol, 4) : 0.0,
                'uno_pesos'      => $unoP,
                'uno_uni'        => $vVol != 0.0 ? round($unoP / $vVol, 4) : 0.0,
            ];
        }

        // 3. VISTA OPERATIVA:
        // 3A. Mezcla de Canales de Venta (Rubros 2..8)
        $canalesVenta = [];
        foreach ([2, 3, 4, 5, 6, 7, 8] as $cid) {
            $mCanal = $buildMetricaRubro($cid);
            $mCanal['participacion_vol_mes']  = $volVentasMesAct != 0.0
                ? round(($mCanal['mes']['actual_volumen'] / $volVentasMesAct) * 100, 2)
                : 0.0;
            $mCanal['participacion_vol_acum'] = $volVentasAcumAct != 0.0
                ? round(($mCanal['acumulado']['actual_volumen'] / $volVentasAcumAct) * 100, 2)
                : 0.0;
            $canalesVenta[] = $mCanal;
        }

        // 3B. Indicadores Operativos Especiales: Eficiencia Volumétrica, Rendimiento EFE y Autoconsumo
        $efeMetric  = $buildMetricaRubro(8);
        $autoMetric = $buildMetricaRubro(16);
        $eficRatioMes  = $volVentasMesAct != 0.0
            ? (($kpiTotalIngresos['mes']['actual_volumen'] - $kpiTotalCosto['mes']['actual_volumen']) / $volVentasMesAct)
            : 0.0;
        $eficRatioAcum = $volVentasAcumAct != 0.0
            ? (($kpiTotalIngresos['acumulado']['actual_volumen'] - $kpiTotalCosto['acumulado']['actual_volumen']) / $volVentasAcumAct)
            : 0.0;
        $rtoRatioMes   = $volVentasMesAct != 0.0
            ? ($efeMetric['mes']['actual_volumen'] / $volVentasMesAct)
            : 0.0;

        $ritmoYEficiencia = [
            'dias_habiles_mes'     => $diasMesAct,
            'venta_diaria_mes_vol' => $diasMesAct > 0 ? round($volVentasMesAct / $diasMesAct, 2) : 0.0,
            'venta_diaria_comp_vol'=> $diasMesComp > 0 ? round($volVentasMesComp / $diasMesComp, 2) : 0.0,
            'eficiencia_pct_mes'   => round($eficRatioMes * 100, 2),
            'eficiencia_pesos_mes' => round($eficRatioMes * $ventasBaseMesPesos, 2),
            'eficiencia_pct_acum'  => round($eficRatioAcum * 100, 2),
            'rto_efe_pct_mes'      => round($rtoRatioMes * 100, 2),
            'rto_efe_pesos_punto'  => $rtoRatioMes != 0.0 ? round($efeMetric['mes']['actual_pesos'] / ($rtoRatioMes * 100), 2) : 0.0,
            'autoconsumo'          => $autoMetric,
        ];

        // 3C. Semáforo de Gastos Operativos Clave de Ruta y Planta (Personal, Combustible, Mtto Vehicular, Mtto Planta, Cilindros)
        $semaforoGastosOperativos = [];
        foreach ([18, 20, 19, 21, 32, 33, 34] as $gid) {
            $gItem = $buildMetricaRubro($gid);
            $gItem['pct_sobre_gasto_total_mes'] = $kpiGastos['mes']['actual_pesos'] != 0.0
                ? round((abs($gItem['mes']['actual_pesos']) / abs($kpiGastos['mes']['actual_pesos'])) * 100, 2)
                : 0.0;
            $semaforoGastosOperativos[] = $gItem;
        }

        // 3D. Benchmarking de las 14 Plantas (Matriz de Cuadrantes + Ranking)
        $snapPorPlantaAct = $snapActualAll->groupBy('unidad_operativa_id');
        $benchmarkingPlantas = [];

        foreach ($plantas as $p) {
            $pRows = $snapPorPlantaAct->get($p->id, collect())->keyBy('rubro_id');
            $getCell = fn (int $rid, string $col): float => isset($pRows[$rid]) ? (float) $pRows[$rid]->{$col} : 0.0;

            $pVentasMesPesos  = round($getCell(101, 'mes_pesos'), 2);
            $pVentasMesVol    = round($getCell(101, 'mes_volumen'), 2);
            $pVentasMesUni    = round($getCell(101, 'mes_uni'), 4);
            $pVentasAcumPesos = round($getCell(101, 'acum_pesos'), 2);
            $pVentasAcumVol   = round($getCell(101, 'acum_volumen'), 2);
            $pVentasAcumUni   = round($getCell(101, 'acum_uni'), 4);

            $pDiasMes = $getCell(44, 'mes_pesos') ?: 26.0;

            $pUbMesPesos     = round($getCell(104, 'mes_pesos'), 2);
            $pUbMesUni       = round($getCell(104, 'mes_uni'), 4);
            $pUbAcumPesos    = round($getCell(104, 'acum_pesos'), 2);
            $pUbAcumUni      = round($getCell(104, 'acum_uni'), 4);

            $pGastosMesPesos  = round($getCell(105, 'mes_pesos'), 2);
            $pGastosMesUni    = round($getCell(105, 'mes_uni'), 4);
            $pGastosAcumPesos = round($getCell(105, 'acum_pesos'), 2);
            $pGastosAcumUni   = round($getCell(105, 'acum_uni'), 4);

            $pUboMesPesos     = round($getCell(106, 'mes_pesos'), 2);
            $pUboMesUni       = round($getCell(106, 'mes_uni'), 4);
            $pUboAcumPesos    = round($getCell(106, 'acum_pesos'), 2);
            $pUboAcumUni      = round($getCell(106, 'acum_uni'), 4);

            $pUnoMesPesos     = round($getCell(108, 'mes_pesos'), 2);
            $pUnoMesUni       = round($getCell(108, 'mes_uni'), 4);
            $pUnoAcumPesos    = round($getCell(108, 'acum_pesos'), 2);
            $pUnoAcumUni      = round($getCell(108, 'acum_uni'), 4);

            $benchmarkingPlantas[] = [
                'unidad_operativa_id' => $p->id,
                'codigo'              => $p->codigo,
                'nombre'              => $p->nombre,
                'orden_consolidado'   => $p->orden_consolidado,
                'mes' => [
                    'ventas_pesos'     => $pVentasMesPesos,
                    'ventas_volumen'   => $pVentasMesVol,
                    'ventas_uni'       => $pVentasMesUni,
                    'venta_diaria_vol' => $pDiasMes > 0 ? round($pVentasMesVol / $pDiasMes, 2) : 0.0,
                    'ub_pesos'         => $pUbMesPesos,
                    'ub_uni'           => $pUbMesUni,
                    'gastos_pesos'     => $pGastosMesPesos,
                    'gastos_uni'       => $pGastosMesUni,
                    'ubo_pesos'        => $pUboMesPesos,
                    'ubo_uni'          => $pUboMesUni,
                    'uno_pesos'        => $pUnoMesPesos,
                    'uno_uni'          => $pUnoMesUni,
                    'margen_ubo_pct'   => $pVentasMesPesos != 0.0 ? round(($pUboMesPesos / $pVentasMesPesos) * 100, 2) : 0.0,
                    'margen_uno_pct'   => $pVentasMesPesos != 0.0 ? round(($pUnoMesPesos / $pVentasMesPesos) * 100, 2) : 0.0,
                ],
                'acumulado' => [
                    'ventas_pesos'     => $pVentasAcumPesos,
                    'ventas_volumen'   => $pVentasAcumVol,
                    'ventas_uni'       => $pVentasAcumUni,
                    'ub_pesos'         => $pUbAcumPesos,
                    'ub_uni'           => $pUbAcumUni,
                    'gastos_pesos'     => $pGastosAcumPesos,
                    'gastos_uni'       => $pGastosAcumUni,
                    'ubo_pesos'        => $pUboAcumPesos,
                    'ubo_uni'          => $pUboAcumUni,
                    'uno_pesos'        => $pUnoAcumPesos,
                    'uno_uni'          => $pUnoAcumUni,
                    'margen_ubo_pct'   => $pVentasAcumPesos != 0.0 ? round(($pUboAcumPesos / $pVentasAcumPesos) * 100, 2) : 0.0,
                    'margen_uno_pct'   => $pVentasAcumPesos != 0.0 ? round(($pUnoAcumPesos / $pVentasAcumPesos) * 100, 2) : 0.0,
                ],
            ];
        }

        // Calcular promedios de grupo para clasificar cuadrantes (Alto/Bajo Volumen vs Alto/Bajo UBO Unitario)
        $plantasConVol = collect($benchmarkingPlantas)->filter(fn ($bp) => $bp['mes']['ventas_volumen'] > 0);
        $promVolGrupoMes    = $plantasConVol->count() > 0 ? round((float) $plantasConVol->avg('mes.ventas_volumen'), 2) : 0.0;
        $promUboUniGrupoMes = $plantasConVol->count() > 0 ? round((float) $plantasConVol->avg('mes.ubo_uni'), 4) : 0.0;
        $promGastoUniGrupoMes = $plantasConVol->count() > 0 ? round((float) $plantasConVol->avg('mes.gastos_uni'), 4) : 0.0;

        foreach ($benchmarkingPlantas as &$bp) {
            $altoVol = $bp['mes']['ventas_volumen'] >= $promVolGrupoMes;
            $altoUbo = $bp['mes']['ubo_uni'] >= $promUboUniGrupoMes;
            $bp['cuadrante'] = match (true) {
                $altoVol && $altoUbo   => 'ESTRELLA',
                $altoVol && !$altoUbo  => 'GIGANTE_INEFICIENTE',
                !$altoVol && $altoUbo  => 'NICHO_RENTABLE',
                default                => 'CRITICA',
            };
        }
        unset($bp);

        // 4. VISTA ADMINISTRATIVA:
        // 4A. Cascada Financiera Completa (De Ingresos a UNO y Neto Contable)
        $postUboIds = [30, 31, 32, 33, 34];
        $otrosUnoIds = [35, 36, 37];

        $sumRubrosScope = function (array $ids, string $periodoKey, string $campo) use ($buildMetricaRubro): float {
            $total = 0.0;
            foreach ($ids as $id) {
                $m = $buildMetricaRubro($id);
                $signo = $m['signo'] === '-' ? -1.0 : 1.0;
                $val = (float) $m[$periodoKey][$campo];
                // Respetar cómo se resta o suma en la cascada hacia abajo
                $total += ($val >= 0 && $m['signo'] === '-') ? -$val : $val;
            }
            return round($total, 2);
        };

        $postUboImpactoMes  = round($kpiUBONeto['mes']['actual_pesos'] - $kpiUBO['mes']['actual_pesos'], 2);
        $postUboImpactoAcum = round($kpiUBONeto['acumulado']['actual_pesos'] - $kpiUBO['acumulado']['actual_pesos'], 2);
        $otrosImpactoMes    = round($kpiUNO['mes']['actual_pesos'] - $kpiUBONeto['mes']['actual_pesos'], 2);
        $otrosImpactoAcum   = round($kpiUNO['acumulado']['actual_pesos'] - $kpiUBONeto['acumulado']['actual_pesos'], 2);

        $cascadaFinanciera = [
            [
                'paso'      => 1,
                'clave'     => 'TOTAL_INGRESOS',
                'etiqueta'  => 'Ingresos Totales',
                'tipo'      => 'TOTAL_INICIAL',
                'mes_pesos' => $kpiTotalIngresos['mes']['actual_pesos'],
                'mes_uni'   => $kpiTotalIngresos['mes']['actual_uni'],
                'acum_pesos'=> $kpiTotalIngresos['acumulado']['actual_pesos'],
                'acum_uni'  => $kpiTotalIngresos['acumulado']['actual_uni'],
            ],
            [
                'paso'      => 2,
                'clave'     => 'TOTAL_COSTO',
                'etiqueta'  => '(-) Costo de Ventas',
                'tipo'      => 'EGRESO',
                'mes_pesos' => -abs($kpiTotalCosto['mes']['actual_pesos']),
                'mes_uni'   => -abs($kpiTotalCosto['mes']['actual_uni']),
                'acum_pesos'=> -abs($kpiTotalCosto['acumulado']['actual_pesos']),
                'acum_uni'  => -abs($kpiTotalCosto['acumulado']['actual_uni']),
            ],
            [
                'paso'      => 3,
                'clave'     => 'UTILIDAD_BRUTA',
                'etiqueta'  => '(=) Utilidad Bruta (U.B.)',
                'tipo'      => 'SUBTOTAL',
                'mes_pesos' => $kpiUB['mes']['actual_pesos'],
                'mes_uni'   => $kpiUB['mes']['actual_uni'],
                'acum_pesos'=> $kpiUB['acumulado']['actual_pesos'],
                'acum_uni'  => $kpiUB['acumulado']['actual_uni'],
            ],
            [
                'paso'      => 4,
                'clave'     => 'TOTAL_GASTOS',
                'etiqueta'  => '(-) Gastos Operativos',
                'tipo'      => 'EGRESO',
                'mes_pesos' => -abs($kpiGastos['mes']['actual_pesos']),
                'mes_uni'   => -abs($kpiGastos['mes']['actual_uni']),
                'acum_pesos'=> -abs($kpiGastos['acumulado']['actual_pesos']),
                'acum_uni'  => -abs($kpiGastos['acumulado']['actual_uni']),
            ],
            [
                'paso'      => 5,
                'clave'     => 'UBO',
                'etiqueta'  => '(=) U.B.O.',
                'tipo'      => 'SUBTOTAL_DESTACADO',
                'mes_pesos' => $kpiUBO['mes']['actual_pesos'],
                'mes_uni'   => $kpiUBO['mes']['actual_uni'],
                'acum_pesos'=> $kpiUBO['acumulado']['actual_pesos'],
                'acum_uni'  => $kpiUBO['acumulado']['actual_uni'],
            ],
            [
                'paso'      => 6,
                'clave'     => 'POST_UBO',
                'etiqueta'  => '(-/+) Gastos Post-UBO (Deprec, Cilindros, Mtto)',
                'tipo'      => 'AJUSTE',
                'mes_pesos' => $postUboImpactoMes,
                'mes_uni'   => $volVentasMesAct != 0.0 ? round($postUboImpactoMes / $volVentasMesAct, 4) : 0.0,
                'acum_pesos'=> $postUboImpactoAcum,
                'acum_uni'  => $volVentasAcumAct != 0.0 ? round($postUboImpactoAcum / $volVentasAcumAct, 4) : 0.0,
            ],
            [
                'paso'      => 7,
                'clave'     => 'UBO_NETO',
                'etiqueta'  => '(=) U.B.O. Neto',
                'tipo'      => 'SUBTOTAL',
                'mes_pesos' => $kpiUBONeto['mes']['actual_pesos'],
                'mes_uni'   => $kpiUBONeto['mes']['actual_uni'],
                'acum_pesos'=> $kpiUBONeto['acumulado']['actual_pesos'],
                'acum_uni'  => $kpiUBONeto['acumulado']['actual_uni'],
            ],
            [
                'paso'      => 8,
                'clave'     => 'OTROS_IMPUESTOS_PRORR',
                'etiqueta'  => '(-/+) Impuestos, Ut. Extra y Prorrateos',
                'tipo'      => 'AJUSTE',
                'mes_pesos' => $otrosImpactoMes,
                'mes_uni'   => $volVentasMesAct != 0.0 ? round($otrosImpactoMes / $volVentasMesAct, 4) : 0.0,
                'acum_pesos'=> $otrosImpactoAcum,
                'acum_uni'  => $volVentasAcumAct != 0.0 ? round($otrosImpactoAcum / $volVentasAcumAct, 4) : 0.0,
            ],
            [
                'paso'      => 9,
                'clave'     => 'UNO',
                'etiqueta'  => '(=) U.N.O.',
                'tipo'      => 'TOTAL_FINAL',
                'mes_pesos' => $kpiUNO['mes']['actual_pesos'],
                'mes_uni'   => $kpiUNO['mes']['actual_uni'],
                'acum_pesos'=> $kpiUNO['acumulado']['actual_pesos'],
                'acum_uni'  => $kpiUNO['acumulado']['actual_uni'],
            ],
            [
                'paso'      => 10,
                'clave'     => 'NETO_CONTABLE',
                'etiqueta'  => '(=) Neto Contable (Tras EFE / Planeación / RT)',
                'tipo'      => 'TOTAL_CONTABLE',
                'mes_pesos' => $kpiNetoContable['mes']['actual_pesos'],
                'mes_uni'   => $kpiNetoContable['mes']['actual_uni'],
                'acum_pesos'=> $kpiNetoContable['acumulado']['actual_pesos'],
                'acum_uni'  => $kpiNetoContable['acumulado']['actual_uni'],
            ],
        ];

        // 4B. Pareto de Gastos + Conciliación Contable (Balanza vs Ajustes vs CAS/CAE vs Planeación vs RT)
        $periodosScopeActIds = $this->db()->table('periodos_mensuales')
            ->where('giro_id', $giroId)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->whereIn('unidad_operativa_id', $plantaIdsFiltro)
            ->pluck('id')
            ->all();

        $conciliacionPorRubro = $this->db()->table('cat_conceptos_cedula as c')
            ->leftJoin('cedula_gastos_conciliacion as g', function ($join) use ($periodosScopeActIds) {
                $join->on('g.concepto_id', '=', 'c.id')
                     ->whereIn('g.periodo_id', !empty($periodosScopeActIds) ? $periodosScopeActIds : [0]);
            })
            ->where('c.giro_id', $giroId)
            ->whereIn('c.rubro_ubo_id', array_merge(range(18, 27), range(30, 34)))
            ->groupBy('c.rubro_ubo_id')
            ->select([
                'c.rubro_ubo_id',
                DB::raw('SUM(COALESCE(g.importe_contable, 0)) as importe_contable'),
                DB::raw('SUM(COALESCE(g.ajuste_gastos, 0)) as ajuste_gastos'),
                DB::raw('SUM(COALESCE(g.conciliable_ubo, 0)) as conciliable_ubo'),
                DB::raw('SUM(COALESCE(g.planeacion_contra, 0)) as planeacion_contra'),
                DB::raw('SUM(COALESCE(g.importe_rt, 0)) as importe_rt'),
                DB::raw('SUM(COALESCE(g.total_ubo, 0)) as total_ubo'),
            ])
            ->get()
            ->keyBy('rubro_ubo_id');

        $paretoGastos = [];
        $totalGastoBaseMes = abs($kpiGastos['mes']['actual_pesos']) ?: 1.0;

        foreach (array_merge(range(18, 29), range(30, 34)) as $rgId) {
            $gRow = $buildMetricaRubro($rgId);
            $conc = $conciliacionPorRubro->get($rgId);

            $gRow['pct_del_gasto_mes'] = round((abs($gRow['mes']['actual_pesos']) / $totalGastoBaseMes) * 100, 2);
            $gRow['conciliacion_mes']  = [
                'importe_contable'  => $conc ? round((float) $conc->importe_contable, 2) : $gRow['mes']['actual_pesos'],
                'ajuste_gastos'     => $conc ? round((float) $conc->ajuste_gastos, 2) : 0.0,
                'conciliable_ubo'   => $conc ? round((float) $conc->conciliable_ubo, 2) : 0.0,
                'planeacion_contra' => $conc ? round((float) $conc->planeacion_contra, 2) : 0.0,
                'importe_rt'        => $conc ? round((float) $conc->importe_rt, 2) : 0.0,
                'total_ubo'         => $conc ? round((float) $conc->total_ubo, 2) : $gRow['mes']['actual_pesos'],
            ];

            $paretoGastos[] = $gRow;
        }

        // Ordenar los gastos operativos por magnitud en el mes actual (Pareto)
        usort($paretoGastos, fn ($a, $b) => abs($b['mes']['actual_pesos']) <=> abs($a['mes']['actual_pesos']));

        // 4C. Costo de Abasto por Proveedor (Rubros 45..50 + Bonificación Invalle 15)
        $comprasTotalMetric = $buildMetricaRubro(13);
        $volComprasMes = abs($comprasTotalMetric['mes']['actual_volumen']) ?: 1.0;
        $abastoProveedores = [];

        foreach ([45, 46, 47, 48, 49, 50] as $provRubroId) {
            $pRow = $buildMetricaRubro($provRubroId);
            $pRow['participacion_compras_vol_mes'] = round((abs($pRow['mes']['actual_volumen']) / $volComprasMes) * 100, 2);
            $abastoProveedores[] = $pRow;
        }

        // 4D. Matriz de Control de Cierre y Auditoría (14 Plantas)
        $periodosActAll = $this->db()->table('periodos_mensuales')
            ->where('giro_id', $giroId)
            ->where('anio', $anio)
            ->where('mes', $mes)
            ->get()
            ->keyBy('unidad_operativa_id');

        $costosContablesAll = $this->db()->table('cedula_costo_inventario')
            ->whereIn('periodo_id', $periodosActAll->pluck('id')->all() ?: [0])
            ->get()
            ->keyBy('periodo_id');

        $controlCierrePlantas = [];
        foreach ($plantas as $p) {
            $per  = $periodosActAll->get($p->id);
            $cInv = $per ? $costosContablesAll->get($per->id) : null;
            $pSnap = $snapPorPlantaAct->get($p->id, collect())->keyBy('rubro_id');

            $ventaCedulaVol  = isset($pSnap[101]) ? round((float) $pSnap[101]->mes_volumen, 2) : 0.0;
            $ventaInformeVol = $per ? round((float) $per->venta_informe_diario_vol, 2) : 0.0;
            $costoUboPesos   = isset($pSnap[103]) ? round((float) $pSnap[103]->mes_pesos, 2) : 0.0;
            $costo802Pesos   = $cInv ? round((float) $cInv->costo_contable_802, 2) : 0.0;
            $netoContableP   = isset($pSnap[111]) ? round((float) $pSnap[111]->mes_pesos, 2) : 0.0;
            $resTotBalDivP   = isset($pSnap[114]) ? round((float) $pSnap[114]->mes_pesos, 2) : 0.0;

            $controlCierrePlantas[] = [
                'unidad_operativa_id'     => $p->id,
                'codigo'                  => $p->codigo,
                'nombre'                  => $p->nombre,
                'estatus'                 => $per->estatus ?? 'SIN_ABRIR',
                'dias_habiles'            => $per ? (float) $per->dias_habiles : 0.0,
                'precio_publico_c_iva'    => $per ? (float) $per->precio_publico_c_iva : 0.0,
                'venta_cedula_vol'        => $ventaCedulaVol,
                'venta_informe_diario_vol'=> $ventaInformeVol,
                'dif_volumen_diario'      => $ventaInformeVol != 0.0 ? round($ventaCedulaVol - $ventaInformeVol, 2) : 0.0,
                'costo_ubo_pesos'         => $costoUboPesos,
                'costo_contable_802'      => $costo802Pesos,
                'dif_costo_contable'      => $costo802Pesos != 0.0 ? round($costoUboPesos - $costo802Pesos, 2) : 0.0,
                'saldo_bancos_edo_cta'    => $per ? round((float) $per->saldo_bancos_edo_cta, 2) : 0.0,
                'neto_contable_pesos'     => $netoContableP,
                'res_tot_bal_div_pesos'   => $resTotBalDivP,
            ];
        }

        return [
            'alcance' => [
                'es_consolidado'      => $plantaActiva === null,
                'unidad_operativa_id' => $plantaActiva?->id,
                'titulo'              => $plantaActiva
                    ? "{$plantaActiva->nombre} ({$plantaActiva->codigo})"
                    : "CONSOLIDADO CORPORATIVO ({$plantas->count()} PLANTAS)",
                'unidad_medida'       => $unidadMedida,
                'anio_actual'         => $anio,
                'mes_actual'          => $mes,
                'anio_comparado'      => $anioComp,
                'mes_comparado'       => $mesComp,
                'tipo_comparativo'    => $tipoComparativo,
            ],
            'plantas_catalogo'    => $plantas->map(fn ($p) => [
                'id'                => $p->id,
                'codigo'            => $p->codigo,
                'nombre'            => $p->nombre,
                'unidad_medida'     => $p->unidad_medida,
                'orden_consolidado' => $p->orden_consolidado,
            ])->values(),
            'kpis_principales'    => $kpisPrincipales,
            'tendencia_anual'     => $tendenciaAnual,
            'vista_operativa'     => [
                'ritmo_y_eficiencia'         => $ritmoYEficiencia,
                'mezcla_canales'             => $canalesVenta,
                'semaforo_gastos_operativos' => $semaforoGastosOperativos,
                'promedios_grupo'            => [
                    'volumen_mes'   => $promVolGrupoMes,
                    'ubo_uni_mes'   => $promUboUniGrupoMes,
                    'gasto_uni_mes' => $promGastoUniGrupoMes,
                ],
                'benchmarking_plantas'       => $benchmarkingPlantas,
            ],
            'vista_administrativa' => [
                'cascada_financiera'     => $cascadaFinanciera,
                'pareto_gastos'          => $paretoGastos,
                'abasto_proveedores'     => $abastoProveedores,
                'bonificacion_invalle'   => $buildMetricaRubro(15),
                'efe_neto'               => $buildMetricaRubro(109),
                'rt_neto'                => $buildMetricaRubro(110),
                'neto_contable'          => $kpiNetoContable,
                'control_cierre_plantas' => $controlCierrePlantas,
            ],
        ];
    }
}
