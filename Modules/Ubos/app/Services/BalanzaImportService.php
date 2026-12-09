<?php

namespace Modules\Ubos\Services;

use Modules\Ubos\Models\BalanzaMovimiento;
use Modules\Ubos\Models\CatConceptoCedula;
use Modules\Ubos\Models\CedulaCostoInventario;
use Modules\Ubos\Models\CedulaGastoConciliacion;
use Modules\Ubos\Models\CedulaOtroRubro;
use Modules\Ubos\Models\PeriodoMensual;
use Modules\Ubos\Models\UnidadOperativa;
use Illuminate\Support\Facades\DB;

class BalanzaImportService
{
    /**
     * Parsea directamente un archivo o texto CSV de Balanza de Comprobación
     * (con soporte para columnas extra como Diferencia y % Diferencia, celdas vacías y fila de sumas al final)
     * e importa y sincroniza todas las cédulas del periodo.
     */
    public function importarDesdeCsvTexto(PeriodoMensual $periodo, string $csvContent): int
    {
        $lineas = preg_split('/\r\n|\r|\n/', trim($csvContent));
        $filas  = [];

        foreach ($lineas as $index => $linea) {
            if (trim($linea) === '') {
                continue;
            }

            $cols = str_getcsv($linea);
            $cuentaRaw = trim((string) ($cols[0] ?? ''));

            // Omitir encabezado ("Cuenta Contable") y fila de sumatoria final sin cuenta
            if ($cuentaRaw === '' || stripos($cuentaRaw, 'Cuenta') !== false) {
                continue;
            }

            $filas[] = [
                'cuenta_contable' => $cuentaRaw,
                'descripcion'     => (string) ($cols[1] ?? ''),
                'saldo_inicial'   => $this->limpiarNumero($cols[2] ?? 0),
                'cargos'          => $this->limpiarNumero($cols[3] ?? 0),
                'abonos'          => $this->limpiarNumero($cols[4] ?? 0),
                'saldo_final'     => $this->limpiarNumero($cols[5] ?? 0),
            ];
        }

        $this->importarYSincronizar($periodo, $filas);

        return count($filas);
    }

    private function limpiarNumero(mixed $valor): float
    {
        if ($valor === null || $valor === '') {
            return 0.0;
        }
        $limpio = str_replace([',', '$', ' '], '', (string) $valor);
        return is_numeric($limpio) ? (float) $limpio : 0.0;
    }

    /**
     * Importa masivamente la Balanza de Comprobación de un periodo (Planta + Año + Mes),
     * sincroniza automáticamente los importes contables en todas las cédulas (Gastos, Costo, Otros Rubros)
     * y dispara el recálculo de la cascada UBO.
     *
     * @param PeriodoMensual $periodo
     * @param array<int, array{cuenta_contable: string, descripcion: string, saldo_inicial: float, cargos: float, abonos: float, saldo_final: float}> $filas
     */
    public function importarYSincronizar(PeriodoMensual $periodo, array $filas): void
    {
        DB::connection('ubos')->transaction(function () use ($periodo, $filas) {
            // 1. Preparar y limpiar filas para Bulk Upsert en balanza_movimientos
            $datosUpsert = [];
            $mapaSaldos = [];

            foreach ($filas as $f) {
                $cuenta = trim((string) ($f['cuenta_contable'] ?? $f['cuentacontable'] ?? ''));
                if ($cuenta === '') {
                    continue;
                }

                // Normalizar cuentas de nivel 1 como "114.0" -> "114" o "0806" -> "806"
                // para que coincidan con cat_conceptos_cedula y las validaciones de C-Gastos (806, 808), C-Costos (114, 706, 802) y C-Ingresos (704, 804)
                if (preg_match('/^(\d+)\.0$/', $cuenta, $m)) {
                    $cuenta = $m[1];
                }
                if (preg_match('/^0(\d{3})$/', $cuenta, $m)) {
                    $cuenta = $m[1];
                }

                $saldoInicial = $this->limpiarNumero($f['saldo_inicial'] ?? $f['saldoinicial'] ?? 0);
                $cargos       = $this->limpiarNumero($f['cargos'] ?? 0);
                $abonos       = $this->limpiarNumero($f['abonos'] ?? 0);
                $saldoFinal   = $this->limpiarNumero($f['saldo_final'] ?? $f['saldofinal'] ?? 0);

                $datosUpsert[] = [
                    'periodo_id'      => $periodo->id,
                    'cuenta_contable' => $cuenta,
                    'descripcion'     => trim((string) ($f['descripcion'] ?? '')),
                    'saldo_inicial'   => $saldoInicial,
                    'cargos'          => $cargos,
                    'abonos'          => $abonos,
                    'saldo_final'     => $saldoFinal,
                ];

                $saldosItem = [
                    'saldo_inicial' => $saldoInicial,
                    'cargos'        => $cargos,
                    'abonos'        => $abonos,
                    'saldo_final'   => $saldoFinal,
                ];

                $mapaSaldos[$cuenta] = $saldosItem;
                // Registrar también alias con cero a la izquierda (ej. "0114", "0806") por compatibilidad
                if (preg_match('/^\d{3}$/', $cuenta)) {
                    $mapaSaldos['0' . $cuenta] = $saldosItem;
                }
            }

            // Limpiar posibles cuentas de nivel 1 con cero inicial duplicadas de pruebas previas (ej. "0806" vs "806")
            BalanzaMovimiento::where('periodo_id', $periodo->id)
                ->whereRaw("cuenta_contable REGEXP '^0[0-9]{3}$'")
                ->delete();

            // Upsert en bloques de 500 para máxima velocidad en MySQL
            foreach (array_chunk($datosUpsert, 500) as $chunk) {
                BalanzaMovimiento::upsert(
                    $chunk,
                    ['periodo_id', 'cuenta_contable'],
                    ['descripcion', 'saldo_inicial', 'cargos', 'abonos', 'saldo_final']
                );
            }

            // 2. Sincronizar Cédula de Costo de Ventas e Inventario (Cuentas 114, 706, 802, 0806-0003-0001-0001)
            $this->sincronizarCedulaCosto($periodo, $mapaSaldos);

            // 3. Sincronizar Cédula de Gastos Operativos y Post-UBO (Cuentas 0806-xxxx y 0808-xxxx)
            $this->sincronizarCedulaGastos($periodo, $mapaSaldos);

            // 4. Sincronizar Cédula de Otros Ingresos e Impuestos (Cuentas 0704-xxxx, 810, 812)
            $this->sincronizarCedulaOtrosRubros($periodo, $mapaSaldos);
        });

        // 5. Recalcular Snapshot Mensual + Acumulado YTD de la planta
        app(UboCalculatorService::class)->recalcularDesdeMes(
            $periodo->unidad_operativa_id,
            $periodo->anio,
            $periodo->mes
        );
    }

    private function sincronizarCedulaCosto(PeriodoMensual $periodo, array $mapaSaldos): void
    {
        // IMPORTANTE: Se toma la cuenta de mayor 114 (que suma 0114-0001 Compras + 0114-0003 Mercancías en Tránsito)
        $cta114  = $mapaSaldos['114'] ?? null;
        $cta706  = $mapaSaldos['706'] ?? null;
        $cta802  = $mapaSaldos['802'] ?? $mapaSaldos['0802-0001'] ?? null;
        $ctaAuto = $mapaSaldos['0806-0003-0001-0001'] ?? null;

        $costoInv = CedulaCostoInventario::firstOrNew(['periodo_id' => $periodo->id]);

        if ($cta114) {
            $costoInv->inv_inicial_pesos = $cta114['saldo_inicial'];
            $costoInv->inv_final_pesos   = $cta114['saldo_final'];
        }
        if ($cta706) {
            $costoInv->descuentos_compra_pesos = $cta706['abonos'] - $cta706['cargos'];
        }
        if ($cta802) {
            $costoInv->costo_contable_802 = $cta802['cargos'] - $cta802['abonos'];
        }
        if ($ctaAuto) {
            $costoInv->autoconsumo_pesos = $ctaAuto['cargos'] - $ctaAuto['abonos'];
        }

        $costoInv->save();
    }

    private function sincronizarCedulaGastos(PeriodoMensual $periodo, array $mapaSaldos): void
    {
        $conceptosGastos = CatConceptoCedula::where('giro_id', $periodo->giro_id)
            ->whereIn('cedula', ['CEDULA_GASTOS_OPERATIVOS', 'CEDULA_GASTOS_POST_UBO'])
            ->get();

        $existentes = CedulaGastoConciliacion::where('periodo_id', $periodo->id)
            ->get()
            ->keyBy('concepto_id');

        $upserts = [];
        foreach ($conceptosGastos as $concepto) {
            $actual = $existentes->get($concepto->id);
            $importeContable = 0.0;

            if ($concepto->codigo_cuenta && isset($mapaSaldos[$concepto->codigo_cuenta])) {
                $mov = $mapaSaldos[$concepto->codigo_cuenta];
                $importeContable = $mov['cargos'] - $mov['abonos'];
            }

            $upserts[] = [
                'periodo_id'        => $periodo->id,
                'concepto_id'       => $concepto->id,
                'importe_contable'  => $importeContable,
                'ajuste_gastos'     => $actual ? $actual->ajuste_gastos : 0.0,
                'conciliable_ubo'   => $actual ? $actual->conciliable_ubo : 0.0,
                'planeacion_contra' => $actual ? $actual->planeacion_contra : 0.0,
                'importe_rt'        => $actual ? $actual->importe_rt : 0.0,
            ];
        }

        if (!empty($upserts)) {
            CedulaGastoConciliacion::upsert(
                $upserts,
                ['periodo_id', 'concepto_id'],
                ['importe_contable']
            );
        }
    }

    private function sincronizarCedulaOtrosRubros(PeriodoMensual $periodo, array $mapaSaldos): void
    {
        $conceptosOtros = CatConceptoCedula::where('giro_id', $periodo->giro_id)
            ->whereIn('cedula', ['CEDULA_OTROS_INGRESOS', 'CEDULA_OTROS_IMPUESTOS'])
            ->whereNotNull('codigo_cuenta')
            ->get();

        $existentes = CedulaOtroRubro::where('periodo_id', $periodo->id)
            ->get()
            ->keyBy('concepto_id');

        $upserts = [];
        foreach ($conceptosOtros as $concepto) {
            $actual = $existentes->get($concepto->id);
            $cta = $concepto->codigo_cuenta;
            $importeContable = 0.0;

            if (isset($mapaSaldos[$cta])) {
                $mov = $mapaSaldos[$cta];
                $importeContable = $concepto->naturaleza_contable === 'ABONO_MAS_CARGO_MENOS'
                    ? ($mov['abonos'] - $mov['cargos'])
                    : ($mov['cargos'] - $mov['abonos']);
            }

            // Regla especial Gaseras: La línea 0704-0005 en Cédula Otros Ingresos suma también 0704-0007 (Arrendamientos)
            if ($cta === '0704-0005' && isset($mapaSaldos['0704-0007'])) {
                $movArr = $mapaSaldos['0704-0007'];
                $importeContable += ($movArr['abonos'] - $movArr['cargos']);
            }

            $ajuste     = $actual ? $actual->ajuste_otros : 0.0;
            $planFavor  = $actual ? $actual->planeacion_favor : 0.0;
            $neto       = $importeContable + $ajuste - $planFavor;

            $upserts[] = [
                'periodo_id'       => $periodo->id,
                'concepto_id'      => $concepto->id,
                'importe_contable' => $importeContable,
                'ajuste_otros'     => $ajuste,
                'planeacion_favor' => $planFavor,
                'importe_neto'     => $neto,
            ];
        }

        if (!empty($upserts)) {
            CedulaOtroRubro::upsert(
                $upserts,
                ['periodo_id', 'concepto_id'],
                ['importe_contable', 'importe_neto']
            );
        }
    }

    /**
     * Resuelve el ID numérico de la empresa en A3 a partir de la Unidad Operativa o su Empresa asociada.
     */
    public function resolverEmpresaA3Id(UnidadOperativa $unidad, ?int $empresaA3IdOverride = null): int
    {
        if ($empresaA3IdOverride !== null) {
            return $empresaA3IdOverride;
        }

        if ($unidad->codigo !== null && is_numeric($unidad->codigo)) {
            return (int) $unidad->codigo;
        }

        $unidad->loadMissing('empresa');
        if ($unidad->empresa && $unidad->empresa->codigo !== null && is_numeric($unidad->empresa->codigo)) {
            return (int) $unidad->empresa->codigo;
        }

        return (int) ($unidad->empresa_id ?: $unidad->id);
    }

    /**
     * Consulta directamente en la conexión `a3` la función correspondiente:
     * - Si la Unidad Operativa (o su Empresa como respaldo) tiene valor en `consolidado`,
     *   ejecuta `a3web.co_com_balanza_comprobacion` enviando únicamente `ejercicioParams`,
     *   `periodoMesParams` y `grupoParams`.
     * - En caso contrario, ejecuta `a3web.co_rep_balanza_comprobacion` (balanza individual).
     *
     * Importa las cuentas en `balanza_movimientos`, sincroniza todas las cédulas y recalcula el UBO.
     *
     * @param PeriodoMensual $periodo
     * @param int|null $empresaA3Id ID de la empresa en A3 (solo aplica para balanza individual)
     * @param string $cuentaInicial Cuenta inicial para el SP individual de A3
     * @param string $cuentaFinal Cuenta final para el SP individual de A3
     * @param int $nivelMaximo Nivel máximo de desglose (solo aplica para SP individual)
     * @param bool $recalcular Si es true, ejecuta el recálculo del snapshot UBO al finalizar el mes
     * @param string|null $grupoConsolidadoOverride Override opcional para `grupoParams` (por defecto lee BD)
     * @return int Total de cuentas obtenidas e importadas
     */
    public function sincronizarDesdeA3(
        PeriodoMensual $periodo,
        ?int $empresaA3Id = null,
        string $cuentaInicial = '0000-0000-0000-0000-0000',
        string $cuentaFinal = '9999-9999-9999-9999-9999',
        int $nivelMaximo = 5,
        bool $recalcular = true,
        ?string $grupoConsolidadoOverride = null
    ): int {
        $periodo->loadMissing('unidadOperativa.empresa');

        $ejercicio = (int) $periodo->anio;
        $mes       = (int) $periodo->mes;

        $grupoConsolidado = $periodo->unidadOperativa
            ? $this->resolverGrupoConsolidado($periodo->unidadOperativa, $grupoConsolidadoOverride)
            : ($grupoConsolidadoOverride !== null && trim($grupoConsolidadoOverride) !== ''
                ? trim($grupoConsolidadoOverride)
                : null);

        if ($grupoConsolidado !== null) {
            $registros = DB::connection('a3')->select(
                'SELECT * FROM a3web.co_con_balanza_comprobacion(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $ejercicio,
                    $mes,
                    $grupoConsolidado,
                    false,
                    false,
                    false,
                    '0100',
                    '0951-0002',
                    false,
                    false
                ]
            );
        } else {
            $idEmpresa = $periodo->unidadOperativa
                ? $this->resolverEmpresaA3Id($periodo->unidadOperativa, $empresaA3Id)
                : (int) ($empresaA3Id ?? $periodo->unidad_operativa_id);
            $nivelMax = (int) $nivelMaximo;

            $registros = DB::connection('a3')->select(
                'SELECT * FROM a3web.co_rep_balanza_comprobacion(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $idEmpresa,
                    $ejercicio,
                    $mes,
                    $cuentaInicial,
                    $cuentaFinal,
                    $nivelMax,
                    false,
                    false,
                    false,
                    false,
                ]
            );
        }

        // DB::select devuelve objetos stdClass; normalizamos claves a minúsculas para importarYSincronizar
        $filas = array_map(
            static fn ($row): array => array_change_key_case((array) $row, CASE_LOWER),
            $registros
        );

        $this->importarYSincronizar($periodo, $filas, $recalcular);

        return count($filas);
    }

    /**
     * Resuelve el código/grupo de balanza consolidada (`grupoParams` para `a3web.co_com_balanza_comprobacion`).
     * Prioridad: override explícito -> unidades_operativas.consolidado -> empresas.consolidado.
     * Si ambos son NULL o vacíos, devuelve null para utilizar la balanza individual.
     */
    public function resolverGrupoConsolidado(UnidadOperativa $unidad, ?string $grupoOverride = null): ?string
    {
        if ($grupoOverride !== null && trim($grupoOverride) !== '') {
            return trim($grupoOverride);
        }

        if ($unidad->consolidado !== null && trim((string) $unidad->consolidado) !== '') {
            return trim((string) $unidad->consolidado);
        }

        $unidad->loadMissing('empresa');
        if ($unidad->empresa && $unidad->empresa->consolidado !== null && trim((string) $unidad->empresa->consolidado) !== '') {
            return trim((string) $unidad->empresa->consolidado);
        }

        return null;
    }

    /**
     * Devuelve la Balanza de Comprobación guardada para el periodo con jerarquía (nivel, ultimonivel,
     * diferencia y porcentajediferencia) lista para pintarse en pantalla.
     */
    public function obtenerBalanzaFormateada(PeriodoMensual $periodo): array
    {
        $movimientos = BalanzaMovimiento::where('periodo_id', $periodo->id)
            ->orderBy('cuenta_contable')
            ->get();

        $cuentas = $movimientos->pluck('cuenta_contable')->all();

        return $movimientos->map(function (BalanzaMovimiento $m) use ($cuentas) {
            $ctaFormatted = preg_match('/^\d{3}$/', $m->cuenta_contable)
                ? '0' . $m->cuenta_contable
                : $m->cuenta_contable;

            $prefijoHija = $ctaFormatted . '-';
            $tieneHijas  = false;
            foreach ($cuentas as $otra) {
                $otraNorm = preg_match('/^\d{3}$/', $otra) ? '0' . $otra : $otra;
                if (str_starts_with($otraNorm, $prefijoHija)) {
                    $tieneHijas = true;
                    break;
                }
            }

            $nivel        = substr_count($ctaFormatted, '-') + 1;
            $ultimoNivel  = $tieneHijas ? 'N' : 'S';
            $saldoInicial = round((float) $m->saldo_inicial, 2);
            $cargos       = round((float) $m->cargos, 2);
            $abonos       = round((float) $m->abonos, 2);
            $saldoFinal   = round((float) $m->saldo_final, 2);
            $diferencia   = round($saldoFinal - $saldoInicial, 2);
            $pctDif       = $saldoInicial != 0.0
                ? round(($diferencia / $saldoInicial) * 100, 2)
                : 0.0;

            return [
                'cuentacontable'       => $ctaFormatted,
                'cuenta_contable'      => $ctaFormatted,
                'descripcion'          => $m->descripcion,
                'saldoinicial'         => $saldoInicial,
                'cargos'               => $cargos,
                'abonos'               => $abonos,
                'ultimonivel'          => $ultimoNivel,
                'nivel'                => $nivel,
                'saldofinal'           => $saldoFinal,
                'diferencia'           => $diferencia,
                'porcentajediferencia' => $pctDif,
            ];
        })->sortBy('cuentacontable')->values()->all();
    }
}
