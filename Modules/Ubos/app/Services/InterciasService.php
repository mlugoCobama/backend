<?php

namespace Modules\Ubos\Services;

use Modules\Ubos\Models\BalanzaMovimiento;
use Modules\Ubos\Models\CatInterciaAlias;
use Modules\Ubos\Models\CatInterciaEmpresa;
use Modules\Ubos\Models\CatInterciaTipoCuenta;
use Modules\Ubos\Models\PeriodoMensual;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InterciasService
{
    /**
     * Ramas estándar de balanza que contienen cuentas intercompañías por diseño,
     * usadas para alertar posibles empresas aún no homologadas en el catálogo.
     * Formato: prefijo => nivel esperado donde aparece el nombre de la empresa.
     */
    private const RAMAS_INTERCIAS_ALERTA = [
        '0108-'      => 2,
        '0125-'      => 2,
        '0112-8000-' => 3,
        '0402-8000-' => 3,
        '0404-8000-' => 3,
    ];

    /**
     * Normaliza un nombre para búsqueda insensible a mayúsculas, acentos,
     * puntuación (puntos, comas, asteriscos, paréntesis, guiones) y espacios múltiples.
     */
    public static function normalizarTexto(string $texto): string
    {
        $upper = mb_strtoupper($texto, 'UTF-8');
        $sinAcentos = strtr($upper, [
            'Á' => 'A', 'À' => 'A', 'Ä' => 'A', 'Â' => 'A',
            'É' => 'E', 'È' => 'E', 'Ë' => 'E', 'Ê' => 'E',
            'Í' => 'I', 'Ì' => 'I', 'Ï' => 'I', 'Î' => 'I',
            'Ó' => 'O', 'Ò' => 'O', 'Ö' => 'O', 'Ô' => 'O',
            'Ú' => 'U', 'Ù' => 'U', 'Ü' => 'U', 'Û' => 'U',
            'Ñ' => 'N',
        ]);

        $limpio = preg_replace('/[^A-Z0-9]+/', ' ', $sinAcentos) ?? $sinAcentos;
        return trim($limpio);
    }

    /**
     * Remueve sufijos societarios mexicanos al final de un texto ya normalizado
     * (S A DE C V, SA DE CV, S DE R L, S C, A C, etc.) para empatar variantes menores.
     */
    public static function normalizarSinSociedad(string $textoNormalizado): string
    {
        $patrones = [
            '/\s+XAXXX$/',
            '/\s+S\s+A\s+P\s+I\s+DE\s+C\s+V$/',
            '/\s+SAPI\s+DE\s+CV$/',
            '/\s+S\s+DE\s+R\s+L\s+DE\s+C\s+V$/',
            '/\s+S\s+DE\s+RL\s+DE\s+CV$/',
            '/\s+S\s+DE\s+R\s+L$/',
            '/\s+S\s+DE\s+RL$/',
            '/\s+S\s+A\s+DE\s+C\s+V$/',
            '/\s+S\s+A\s+DE\s+CV$/',
            '/\s+SA\s+DE\s+C\s+V$/',
            '/\s+SA\s+DE\s+CV$/',
            '/\s+SADE\s+CV$/',
            '/\s+A\s+S\s+DE\s+C\s+V$/',
            '/\s+S\s+A\s+DE\s+C$/',
            '/\s+DE\s+C\s+V$/',
            '/\s+DE\s+CV$/',
            '/\s+S\s+A$/',
            '/\s+SA$/',
            '/\s+S\s+C$/',
            '/\s+SC$/',
            '/\s+A\s+C$/',
            '/\s+AC$/',
        ];

        $resultado = trim($textoNormalizado);
        $cambio = true;
        while ($cambio) {
            $cambio = false;
            foreach ($patrones as $patron) {
                $nuevo = preg_replace($patron, '', $resultado);
                if ($nuevo !== null && $nuevo !== $resultado) {
                    $resultado = trim($nuevo);
                    $cambio = true;
                }
            }
        }

        return $resultado;
    }

    /**
     * Formatea cuentas de nivel 1 de 3 dígitos (ej. "404" -> "0404") para consistencia visual y de prefijos.
     */
    public static function formatearCuenta(string $cuenta): string
    {
        $cta = trim($cuenta);
        if (preg_match('/^\d{3}$/', $cta)) {
            return '0' . $cta;
        }
        return $cta;
    }

    /**
     * Punto de entrada principal: consulta las balanzas ya sincronizadas en `balanza_movimientos`
     * para el Año y Mes indicados, busca coincidencias contra el catálogo de homologación
     * (`cat_intercias_empresas`, `cat_intercias_alias`, `cat_intercias_tipos_cuenta`)
     * y arma el resumen, detalle, conciliación espejo, matriz y alertas sin homologar.
     *
     * @param array{
     *   anio: int,
     *   mes: int,
     *   giro_id?: int|null,
     *   unidad_operativa_id?: int|null,
     *   intercia_empresa_id?: int|null,
     *   tipo_cuenta?: string|null,
     *   solo_tipo_cta?: bool,
     *   incluir_misma_empresa?: bool,
     *   ocultar_sin_movimiento?: bool
     * } $filtros
     */
    public function obtenerResumenIntercias(array $filtros): array
    {
        $anio = (int) $filtros['anio'];
        $mes  = (int) $filtros['mes'];
        $giroId = !empty($filtros['giro_id']) ? (int) $filtros['giro_id'] : null;
        $unidadOperativaId = !empty($filtros['unidad_operativa_id']) ? (int) $filtros['unidad_operativa_id'] : null;

        // 1. Cargar catálogo en memoria para búsqueda O(1)
        $catalogo = $this->cargarCatalogoEnMemoria();

        // 2. Obtener todos los periodos sincronizados del año/mes (aunque filtremos por unidad,
        //    para conciliación espejo conviene conocer si la contraparte también tiene balanza)
        $queryPeriodos = PeriodoMensual::with(['unidadOperativa.empresa', 'unidadOperativa.giro'])
            ->where('anio', $anio)
            ->where('mes', $mes);

        if ($giroId !== null) {
            $queryPeriodos->where('giro_id', $giroId);
        }

        $periodos = $queryPeriodos->get();

        // Cargar movimientos de balanza de esos periodos en una sola consulta optimizada
        $periodoIds = $periodos->pluck('id')->all();
        $movimientosPorPeriodo = empty($periodoIds)
            ? collect()
            : BalanzaMovimiento::whereIn('periodo_id', $periodoIds)
                ->orderBy('cuenta_contable')
                ->get()
                ->groupBy('periodo_id');

        $balanzas = [];
        foreach ($periodos as $periodo) {
            $movs = $movimientosPorPeriodo->get($periodo->id, collect());
            if ($movs->isEmpty()) {
                continue;
            }

            $unidad  = $periodo->unidadOperativa;
            $empresa = $unidad?->empresa;

            $filas = $movs->map(static fn (BalanzaMovimiento $m): array => [
                'cuenta_contable' => $m->cuenta_contable,
                'descripcion'     => $m->descripcion,
                'saldo_inicial'   => (float) $m->saldo_inicial,
                'cargos'          => (float) $m->cargos,
                'abonos'          => (float) $m->abonos,
                'saldo_final'     => (float) $m->saldo_final,
            ])->all();

            $balanzas[] = [
                'periodo_id'          => $periodo->id,
                'unidad_operativa_id' => $periodo->unidad_operativa_id,
                'unidad_codigo'       => $unidad?->codigo ?? '',
                'unidad_nombre'       => $unidad?->nombre ?? "Unidad #{$periodo->unidad_operativa_id}",
                'empresa_id'          => $empresa?->id,
                'empresa_razon'       => $empresa?->razon_social ?? ($unidad?->nombre ?? ''),
                'giro_id'             => $periodo->giro_id,
                'giro_nombre'         => $unidad?->giro?->nombre ?? '',
                'estatus_periodo'     => $periodo->estatus,
                'filas'               => $filas,
            ];
        }

        return $this->procesarBalanzasEnMemoria($balanzas, $catalogo, $filtros, $unidadOperativaId);
    }

    /**
     * Permite ejecutar el mismo motor de detección y conciliación directamente sobre
     * textos CSV de balanzas (útil para simulación, auditoría rápida o pruebas sin BD).
     *
     * @param array<int, array{nombre: string, csv: string}> $archivos
     */
    public function analizarBalanzasCsv(array $archivos, array $filtros = []): array
    {
        $catalogo = $this->cargarCatalogoEnMemoria();
        $balanzas = [];

        foreach ($archivos as $idx => $item) {
            $parsed = self::parsearBalanzaCsv((string) ($item['csv'] ?? ''), (string) ($item['nombre'] ?? ''));
            $balanzas[] = [
                'periodo_id'          => $idx + 1,
                'unidad_operativa_id' => $idx + 1,
                'unidad_codigo'       => 'CSV-' . ($idx + 1),
                'unidad_nombre'       => $parsed['empresa_nombre'],
                'empresa_id'          => null,
                'empresa_razon'       => $parsed['empresa_nombre'],
                'giro_id'             => 1,
                'giro_nombre'         => 'CSV',
                'estatus_periodo'     => 'SIMULACION',
                'filas'               => $parsed['filas'],
            ];
        }

        return $this->procesarBalanzasEnMemoria($balanzas, $catalogo, $filtros, null);
    }

    /**
     * Parsea el formato estándar de Balanza de Comprobación CSV (Operativo X .01 - Contabilidad).
     *
     * @return array{empresa_nombre: string, reporte_periodo: string, filas: array<int, array<string, mixed>>}
     */
    public static function parsearBalanzaCsv(string $csvContent, string $nombreFallback = 'EMPRESA'): array
    {
        $lineas = preg_split('/\r\n|\r|\n/', trim($csvContent));
        $empresaNombre = trim($nombreFallback);
        $reportePeriodo = '';
        $filas = [];

        foreach ($lineas as $idx => $linea) {
            if (trim($linea) === '') {
                continue;
            }
            $cols = str_getcsv($linea);
            $c0 = trim((string) ($cols[0] ?? ''));

            if ($idx === 0 && $c0 !== '' && !preg_match('/^\d/', $c0) && stripos($c0, 'Cuenta') === false) {
                $empresaNombre = $c0;
                continue;
            }

            if (stripos($c0, 'Balanza') !== false) {
                $reportePeriodo = trim((string) ($cols[7] ?? $cols[1] ?? ''));
                continue;
            }

            if ($c0 === '' || stripos($c0, 'Cuenta') !== false) {
                continue;
            }

            if (!preg_match('/^\d/', $c0)) {
                continue;
            }

            $limpiar = static function (mixed $v): float {
                if ($v === null || $v === '') {
                    return 0.0;
                }
                $s = str_replace([',', '$', ' '], '', (string) $v);
                return is_numeric($s) ? (float) $s : 0.0;
            };

            $filas[] = [
                'cuenta_contable' => $c0,
                'descripcion'     => trim((string) ($cols[1] ?? '')),
                'saldo_inicial'   => $limpiar($cols[2] ?? 0),
                'cargos'          => $limpiar($cols[3] ?? 0),
                'abonos'          => $limpiar($cols[4] ?? 0),
                'saldo_final'     => $limpiar($cols[5] ?? 0),
            ];
        }

        return [
            'empresa_nombre'  => $empresaNombre !== '' ? $empresaNombre : 'EMPRESA',
            'reporte_periodo' => $reportePeriodo,
            'filas'           => $filas,
        ];
    }

    /**
     * Carga el catálogo completo desde BD y construye índices rápidos en memoria.
     */
    public function cargarCatalogoEnMemoria(): array
    {
        $empresas = CatInterciaEmpresa::where('activo', true)
            ->orderBy('nombre_canonico')
            ->get()
            ->map(static fn (CatInterciaEmpresa $e): array => [
                'id'                 => (int) $e->id,
                'nombre_canonico'    => $e->nombre_canonico,
                'nombre_normalizado' => $e->nombre_normalizado,
                'empresa_id'         => $e->empresa_id ? (int) $e->empresa_id : null,
                'grupo_negocio'      => $e->grupo_negocio,
            ])->all();

        $aliases = CatInterciaAlias::where('activo', true)
            ->get()
            ->map(static fn (CatInterciaAlias $a): array => [
                'id'                  => (int) $a->id,
                'intercia_empresa_id' => (int) $a->intercia_empresa_id,
                'nombre_alias'        => $a->nombre_alias,
                'nombre_normalizado'  => $a->nombre_normalizado,
                'solo_prefijo_cuenta' => (string) $a->solo_prefijo_cuenta,
            ])->all();

        $tiposCuenta = CatInterciaTipoCuenta::where('activo', true)
            ->get()
            ->map(static fn (CatInterciaTipoCuenta $t): array => [
                'prefijo_cuenta'      => $t->prefijo_cuenta,
                'tipo_cuenta'         => $t->tipo_cuenta,
                'naturaleza_intercia' => $t->naturaleza_intercia,
            ])->all();

        return self::construirIndicesCatalogo($empresas, $aliases, $tiposCuenta);
    }

    /**
     * Construye estructuras de búsqueda O(1) para empresas, alias y prefijos TIPO CTA.
     * Es público y estático para permitir pruebas unitarias/CLI sin depender de conexión BD.
     */
    public static function construirIndicesCatalogo(array $empresas, array $aliases, array $tiposCuenta): array
    {
        $empresasPorId = [];
        $empresasPorUbId = [];
        foreach ($empresas as $emp) {
            $id = (int) $emp['id'];
            $empresasPorId[$id] = $emp;
            if (!empty($emp['empresa_id'])) {
                $empresasPorUbId[(int) $emp['empresa_id']] = $emp;
            }
        }

        $indiceExacto = [];
        $indiceNormalizado = [];
        $indiceSinSociedad = [];

        foreach ($aliases as $alias) {
            $empId = (int) $alias['intercia_empresa_id'];
            if (!isset($empresasPorId[$empId])) {
                continue;
            }

            $prefijosPermitidos = array_values(array_filter(array_map(
                'trim',
                explode(',', (string) ($alias['solo_prefijo_cuenta'] ?? ''))
            )));

            $entry = [
                'alias_id'            => (int) ($alias['id'] ?? 0),
                'nombre_alias'        => (string) $alias['nombre_alias'],
                'nombre_normalizado'  => (string) ($alias['nombre_normalizado'] ?: self::normalizarTexto((string) $alias['nombre_alias'])),
                'intercia_empresa_id' => $empId,
                'empresa_canonica'    => $empresasPorId[$empId]['nombre_canonico'],
                'grupo_negocio'       => $empresasPorId[$empId]['grupo_negocio'] ?? 'GAS',
                'prefijos_permitidos' => $prefijosPermitidos,
            ];

            $claveExacta = mb_strtoupper(trim((string) $alias['nombre_alias']), 'UTF-8');
            $indiceExacto[$claveExacta][] = $entry;
            $indiceNormalizado[$entry['nombre_normalizado']][] = $entry;

            // Solo indexar versión sin sufijo societario si no tiene restricción de prefijo y es suficientemente específica (>= 5 chars)
            if (empty($prefijosPermitidos)) {
                $sinSoc = self::normalizarSinSociedad($entry['nombre_normalizado']);
                if (strlen($sinSoc) >= 5 && !isset($indiceSinSociedad[$sinSoc])) {
                    $indiceSinSociedad[$sinSoc] = $entry;
                }
            }
        }

        // Asegurar que los nombres canónicos también estén en índice normalizado y sin sociedad
        foreach ($empresasPorId as $empId => $emp) {
            $norm = $emp['nombre_normalizado'] ?: self::normalizarTexto($emp['nombre_canonico']);
            $entry = [
                'alias_id'            => 0,
                'nombre_alias'        => $emp['nombre_canonico'],
                'nombre_normalizado'  => $norm,
                'intercia_empresa_id' => $empId,
                'empresa_canonica'    => $emp['nombre_canonico'],
                'grupo_negocio'       => $emp['grupo_negocio'] ?? 'GAS',
                'prefijos_permitidos' => [],
            ];
            if (!isset($indiceNormalizado[$norm])) {
                $indiceNormalizado[$norm][] = $entry;
            }
            $sinSoc = self::normalizarSinSociedad($norm);
            if (strlen($sinSoc) >= 5 && !isset($indiceSinSociedad[$sinSoc])) {
                $indiceSinSociedad[$sinSoc] = $entry;
            }
        }

        // Ordenar tipos de cuenta por longitud de prefijo DESC (específicos antes que genéricos)
        usort($tiposCuenta, static fn (array $a, array $b): int => strlen($b['prefijo_cuenta']) <=> strlen($a['prefijo_cuenta']));

        return [
            'empresas_por_id'    => $empresasPorId,
            'empresas_por_ub_id' => $empresasPorUbId,
            'indice_exacto'      => $indiceExacto,
            'indice_normalizado' => $indiceNormalizado,
            'indice_sin_soc'     => $indiceSinSociedad,
            'tipos_cuenta'       => $tiposCuenta,
        ];
    }

    /**
     * Núcleo puro de análisis: recibe las balanzas cargadas y el catálogo indexado,
     * detecta coincidencias, agrupa subcuentas hijas sin doble conteo,
     * construye la conciliación espejo (A vs B), la matriz de saldos y las alertas sin homologar.
     */
    public function procesarBalanzasEnMemoria(
        array $balanzas,
        array $catalogo,
        array $filtros = [],
        ?int $unidadFiltroId = null
    ): array {
        $soloTipoCta          = (bool) ($filtros['solo_tipo_cta'] ?? false);
        $incluirMismaEmpresa  = (bool) ($filtros['incluir_misma_empresa'] ?? false);
        $ocultarSinMovimiento = (bool) ($filtros['ocultar_sin_movimiento'] ?? false);
        $tipoCuentaFiltro     = !empty($filtros['tipo_cuenta']) ? strtoupper((string) $filtros['tipo_cuenta']) : null;
        $interciaFiltroId     = !empty($filtros['intercia_empresa_id']) ? (int) $filtros['intercia_empresa_id'] : null;

        $empresasSincronizadas = [];
        $canonicasSincronizadas = []; // intercia_empresa_id => true
        $coincidenciasTodas = [];
        $sinHomologarTodas = [];

        foreach ($balanzas as $bal) {
            $origenCanonico = $this->resolverEmpresaOrigen($bal, $catalogo);
            $origenInterciaId = $origenCanonico['id'] ?? null;
            $origenNombreCanonico = $origenCanonico['nombre_canonico'] ?? $bal['unidad_nombre'];

            if ($origenInterciaId !== null) {
                $canonicasSincronizadas[$origenInterciaId] = true;
            }

            // Formatear y ordenar cuentas de esta balanza para detectar jerarquía padre -> subcuentas
            $filasOrdenadas = [];
            foreach ($bal['filas'] as $f) {
                $ctaFmt = self::formatearCuenta((string) $f['cuenta_contable']);
                $filasOrdenadas[] = [
                    'cuenta_raw'      => (string) $f['cuenta_contable'],
                    'cuenta_contable' => $ctaFmt,
                    'nivel'           => substr_count($ctaFmt, '-') + 1,
                    'descripcion'     => trim((string) $f['descripcion']),
                    'saldo_inicial'   => round((float) $f['saldo_inicial'], 2),
                    'cargos'          => round((float) $f['cargos'], 2),
                    'abonos'          => round((float) $f['abonos'], 2),
                    'saldo_final'     => round((float) $f['saldo_final'], 2),
                ];
            }
            usort($filasOrdenadas, static fn (array $a, array $b): int => strcmp($a['cuenta_contable'], $b['cuenta_contable']));

            // Mapa de cuentas de nivel 1 para enriquecer contexto (ej. "0116 ACCIONES, BONOS Y VALORES")
            $cuentasMayorDesc = [];
            foreach ($filasOrdenadas as $fo) {
                if ($fo['nivel'] === 1) {
                    $cuentasMayorDesc[$fo['cuenta_contable']] = $fo['descripcion'];
                }
            }

            // Detectar coincidencias en esta balanza
            $coincidenciasPlanta = [];
            $cuentasMatchedPrefijos = []; // [prefijo => intercia_empresa_id] para evitar doble conteo de hijas

            foreach ($filasOrdenadas as $idx => $fila) {
                $cta = $fila['cuenta_contable'];
                $desc = $fila['descripcion'];
                if ($desc === '') {
                    continue;
                }

                $match = $this->buscarCoincidenciaEnCatalogo($desc, $cta, $catalogo);
                if ($match === null) {
                    continue;
                }

                // Evitar doble conteo si un ancestro ya coincidió con la misma empresa canónica
                $yaContadoEnAncestro = false;
                foreach ($cuentasMatchedPrefijos as $prefPadre => $empPadreId) {
                    if ($empPadreId === $match['intercia_empresa_id'] && str_starts_with($cta, $prefPadre . '-')) {
                        $yaContadoEnAncestro = true;
                        break;
                    }
                }
                if ($yaContadoEnAncestro) {
                    continue;
                }

                $cuentasMatchedPrefijos[$cta] = $match['intercia_empresa_id'];

                // Recolectar subcuentas hijas (conceptos como SERVICIOS, ARRENDAMIENTOS, PRESTAMOS, INSUMOS)
                $subcuentas = [];
                $prefijoHija = $cta . '-';
                $totalFilas = count($filasOrdenadas);
                for ($j = $idx + 1; $j < $totalFilas; $j++) {
                    $cand = $filasOrdenadas[$j];
                    if (!str_starts_with($cand['cuenta_contable'], $prefijoHija)) {
                        break;
                    }
                    $subcuentas[] = [
                        'cuenta_contable' => $cand['cuenta_contable'],
                        'descripcion'     => $cand['descripcion'],
                        'saldo_inicial'   => $cand['saldo_inicial'],
                        'cargos'          => $cand['cargos'],
                        'abonos'          => $cand['abonos'],
                        'saldo_final'     => $cand['saldo_final'],
                        'diferencia'      => round($cand['saldo_final'] - $cand['saldo_inicial'], 2),
                    ];
                }

                $clasificacion = $this->clasificarCuenta($cta, $fila['cuenta_raw'], $catalogo['tipos_cuenta']);
                $esMismaEmpresa = ($origenInterciaId !== null && $origenInterciaId === $match['intercia_empresa_id']);
                $ctaMayor = explode('-', $cta)[0];
                $sinMovimiento = (
                    abs($fila['saldo_inicial']) < 0.005
                    && abs($fila['cargos']) < 0.005
                    && abs($fila['abonos']) < 0.005
                    && abs($fila['saldo_final']) < 0.005
                );

                $registro = [
                    'periodo_id'                  => $bal['periodo_id'],
                    'unidad_operativa_id'         => $bal['unidad_operativa_id'],
                    'unidad_codigo'               => $bal['unidad_codigo'],
                    'empresa_origen'              => $bal['unidad_nombre'],
                    'empresa_origen_razon'        => $bal['empresa_razon'],
                    'empresa_origen_intercia_id'  => $origenInterciaId,
                    'empresa_origen_canonica'     => $origenNombreCanonico,
                    'cuenta_contable'             => $cta,
                    'cuenta_mayor'                => $ctaMayor,
                    'cuenta_mayor_descripcion'    => $cuentasMayorDesc[$ctaMayor] ?? '',
                    'descripcion_balanza'         => $desc,
                    'intercia_empresa_id'         => $match['intercia_empresa_id'],
                    'empresa_destino_canonica'    => $match['empresa_canonica'],
                    'grupo_negocio_destino'       => $match['grupo_negocio'],
                    'alias_coincidencia'          => $match['nombre_alias'],
                    'tipo_coincidencia'           => $match['tipo_coincidencia'],
                    'tipo_cuenta'                 => $clasificacion['tipo_cuenta'],
                    'naturaleza_intercia'         => $clasificacion['naturaleza_intercia'],
                    'prefijo_tipo_cta'            => $clasificacion['prefijo_match'],
                    'en_catalogo_tipo_cta'        => $clasificacion['en_catalogo'],
                    'es_misma_empresa'            => $esMismaEmpresa,
                    'sin_movimiento'              => $sinMovimiento,
                    'saldo_inicial'               => $fila['saldo_inicial'],
                    'cargos'                      => $fila['cargos'],
                    'abonos'                      => $fila['abonos'],
                    'saldo_final'                 => $fila['saldo_final'],
                    'diferencia'                  => round($fila['saldo_final'] - $fila['saldo_inicial'], 2),
                    'subcuentas'                  => $subcuentas,
                ];

                $coincidenciasPlanta[] = $registro;
            }

            // Detectar cuentas en ramas intercompañía que NO empataron con el catálogo
            $alertasPlanta = $this->detectarCuentasSinHomologar(
                $filasOrdenadas,
                $cuentasMatchedPrefijos,
                $bal,
                $origenNombreCanonico,
                $catalogo['tipos_cuenta']
            );

            $empresasSincronizadas[] = [
                'periodo_id'          => $bal['periodo_id'],
                'unidad_operativa_id' => $bal['unidad_operativa_id'],
                'codigo'              => $bal['unidad_codigo'],
                'nombre'              => $bal['unidad_nombre'],
                'razon_social'        => $bal['empresa_razon'],
                'intercia_empresa_id' => $origenInterciaId,
                'nombre_canonico'     => $origenNombreCanonico,
                'estatus_periodo'     => $bal['estatus_periodo'],
                'total_cuentas'       => count($filasOrdenadas),
                'coincidencias_count' => count($coincidenciasPlanta),
                'sin_homologar_count' => count($alertasPlanta),
            ];

            foreach ($coincidenciasPlanta as $c) {
                $coincidenciasTodas[] = $c;
            }
            foreach ($alertasPlanta as $alerta) {
                $sinHomologarTodas[] = $alerta;
            }
        }

        // Aplicar filtros solicitados para la vista de detalle y KPIs
        $coincidenciasFiltradas = array_values(array_filter($coincidenciasTodas, static function (array $c) use (
            $unidadFiltroId,
            $soloTipoCta,
            $incluirMismaEmpresa,
            $ocultarSinMovimiento,
            $tipoCuentaFiltro,
            $interciaFiltroId
        ): bool {
            if ($unidadFiltroId !== null && (int) $c['unidad_operativa_id'] !== $unidadFiltroId) {
                return false;
            }
            if ($soloTipoCta && !$c['en_catalogo_tipo_cta']) {
                return false;
            }
            if (!$incluirMismaEmpresa && $c['es_misma_empresa']) {
                return false;
            }
            if ($ocultarSinMovimiento && $c['sin_movimiento']) {
                return false;
            }
            if ($tipoCuentaFiltro !== null && $c['tipo_cuenta'] !== $tipoCuentaFiltro) {
                return false;
            }
            if ($interciaFiltroId !== null && (int) $c['intercia_empresa_id'] !== $interciaFiltroId) {
                return false;
            }
            return true;
        }));

        // Filtrar alertas si se pidió una unidad específica
        $sinHomologarFiltradas = $unidadFiltroId === null
            ? $sinHomologarTodas
            : array_values(array_filter(
                $sinHomologarTodas,
                static fn (array $a): bool => (int) $a['unidad_operativa_id'] === $unidadFiltroId
            ));

        // Para conciliación espejo (A vs B) usamos todas las balanzas del periodo respetando solo_tipo_cta / tipo_cuenta
        $coincidenciasParaCruce = array_values(array_filter($coincidenciasTodas, static function (array $c) use (
            $soloTipoCta,
            $ocultarSinMovimiento,
            $tipoCuentaFiltro
        ): bool {
            if ($c['es_misma_empresa']) {
                return false;
            }
            if ($soloTipoCta && !$c['en_catalogo_tipo_cta']) {
                return false;
            }
            if ($ocultarSinMovimiento && $c['sin_movimiento']) {
                return false;
            }
            if ($tipoCuentaFiltro !== null && $c['tipo_cuenta'] !== $tipoCuentaFiltro) {
                return false;
            }
            return true;
        }));

        $conciliacionPares = $this->construirConciliacionPares(
            $coincidenciasParaCruce,
            $canonicasSincronizadas,
            $unidadFiltroId,
            $interciaFiltroId,
            $empresasSincronizadas
        );

        $resumenContrapartes = $this->construirResumenPorContraparte($coincidenciasFiltradas);
        $matrizSaldos = $this->construirMatrizSaldos($coincidenciasFiltradas);

        // KPIs agregados
        $totalPorCobrar = 0.0;
        $totalPorPagar = 0.0;
        $totalOtros = 0.0;
        $totalCargos = 0.0;
        $totalAbonos = 0.0;
        $contrapartesUnicas = [];

        foreach ($coincidenciasFiltradas as $c) {
            $contrapartesUnicas[$c['intercia_empresa_id']] = true;
            $totalCargos += $c['cargos'];
            $totalAbonos += $c['abonos'];

            if ($c['naturaleza_intercia'] === 'POR_COBRAR') {
                $totalPorCobrar += $c['saldo_final'];
            } elseif ($c['naturaleza_intercia'] === 'POR_PAGAR') {
                $totalPorPagar += $c['saldo_final'];
            } else {
                $totalOtros += $c['saldo_final'];
            }
        }

        $paresConciliados = 0;
        $paresConDiferencia = 0;
        $paresSinContraparte = 0;
        foreach ($conciliacionPares as $par) {
            if ($par['estatus'] === 'CONCILIADO') {
                $paresConciliados++;
            } elseif ($par['estatus'] === 'DIFERENCIA') {
                $paresConDiferencia++;
            } else {
                $paresSinContraparte++;
            }
        }

        return [
            'filtros_aplicados' => [
                'anio'                   => $filtros['anio'] ?? null,
                'mes'                    => $filtros['mes'] ?? null,
                'giro_id'                => $filtros['giro_id'] ?? null,
                'unidad_operativa_id'    => $unidadFiltroId,
                'intercia_empresa_id'    => $interciaFiltroId,
                'tipo_cuenta'            => $tipoCuentaFiltro,
                'solo_tipo_cta'          => $soloTipoCta,
                'incluir_misma_empresa'  => $incluirMismaEmpresa,
                'ocultar_sin_movimiento' => $ocultarSinMovimiento,
            ],
            'kpis' => [
                'empresas_sincronizadas'  => count($empresasSincronizadas),
                'total_coincidencias'     => count($coincidenciasFiltradas),
                'contrapartes_detectadas' => count($contrapartesUnicas),
                'saldo_por_cobrar'        => round($totalPorCobrar, 2),
                'saldo_por_pagar'         => round($totalPorPagar, 2),
                'saldo_otros'             => round($totalOtros, 2),
                'saldo_neto_total'        => round($totalPorCobrar + $totalPorPagar + $totalOtros, 2),
                'total_cargos_mes'        => round($totalCargos, 2),
                'total_abonos_mes'        => round($totalAbonos, 2),
                'pares_conciliados'       => $paresConciliados,
                'pares_con_diferencia'    => $paresConDiferencia,
                'pares_sin_contraparte'   => $paresSinContraparte,
                'cuentas_sin_homologar'   => count($sinHomologarFiltradas),
            ],
            'empresas_sincronizadas' => $empresasSincronizadas,
            'coincidencias'          => $coincidenciasFiltradas,
            'resumen_contrapartes'   => $resumenContrapartes,
            'conciliacion_pares'     => $conciliacionPares,
            'matriz_saldos'          => $matrizSaldos,
            'sin_homologar'          => $sinHomologarFiltradas,
        ];
    }

    /**
     * Busca la descripción de una cuenta contra los 3 niveles del catálogo en memoria:
     * 1) EXACTA, 2) NORMALIZADA, 3) SIN_SUFIJO_LEGAL.
     */
    private function buscarCoincidenciaEnCatalogo(string $descripcion, string $cuentaFormateada, array $catalogo): ?array
    {
        $exacta = mb_strtoupper(trim($descripcion), 'UTF-8');
        if (isset($catalogo['indice_exacto'][$exacta])) {
            foreach ($catalogo['indice_exacto'][$exacta] as $cand) {
                if ($this->cumplePrefijoPermitido($cuentaFormateada, $cand['prefijos_permitidos'])) {
                    return array_merge($cand, ['tipo_coincidencia' => 'EXACTA']);
                }
            }
        }

        $normalizada = self::normalizarTexto($descripcion);
        if ($normalizada === '') {
            return null;
        }

        if (isset($catalogo['indice_normalizado'][$normalizada])) {
            foreach ($catalogo['indice_normalizado'][$normalizada] as $cand) {
                if ($this->cumplePrefijoPermitido($cuentaFormateada, $cand['prefijos_permitidos'])) {
                    return array_merge($cand, ['tipo_coincidencia' => 'NORMALIZADA']);
                }
            }
        }

        $sinSoc = self::normalizarSinSociedad($normalizada);
        if (strlen($sinSoc) >= 5 && isset($catalogo['indice_sin_soc'][$sinSoc])) {
            $cand = $catalogo['indice_sin_soc'][$sinSoc];
            if ($this->cumplePrefijoPermitido($cuentaFormateada, $cand['prefijos_permitidos'])) {
                return array_merge($cand, ['tipo_coincidencia' => 'SIN_SUFIJO_LEGAL']);
            }
        }

        return null;
    }

    private function cumplePrefijoPermitido(string $cuentaFormateada, array $prefijosPermitidos): bool
    {
        if (empty($prefijosPermitidos)) {
            return true;
        }

        $ctaSinCero = ltrim($cuentaFormateada, '0');
        foreach ($prefijosPermitidos as $pref) {
            $prefFmt = trim($pref);
            if ($prefFmt === '') {
                continue;
            }
            if (
                $cuentaFormateada === $prefFmt
                || str_starts_with($cuentaFormateada, $prefFmt . '-')
                || $ctaSinCero === $prefFmt
                || str_starts_with($ctaSinCero, $prefFmt . '-')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Clasifica una cuenta contable usando el catálogo TIPO CTA. (Cols A-B de datos.xlsx).
     */
    private function clasificarCuenta(string $cuentaFormateada, string $cuentaRaw, array $tiposCuenta): array
    {
        foreach ($tiposCuenta as $tc) {
            $pref = $tc['prefijo_cuenta'];
            if (
                $cuentaFormateada === $pref
                || str_starts_with($cuentaFormateada, $pref . '-')
                || $cuentaRaw === $pref
                || str_starts_with($cuentaRaw, $pref . '-')
            ) {
                return [
                    'tipo_cuenta'         => $tc['tipo_cuenta'],
                    'naturaleza_intercia' => $tc['naturaleza_intercia'],
                    'prefijo_match'       => $pref,
                    'en_catalogo'         => true,
                ];
            }
        }

        // Fallback informativo para cuentas fuera de TIPO CTA. (ej. Inversiones 0116, Cuenta Puente 0125/0105)
        $mayor = explode('-', $cuentaFormateada)[0];
        if ($mayor === '0116') {
            return [
                'tipo_cuenta'         => 'INVERSIONES',
                'naturaleza_intercia' => 'PUENTE_OTROS',
                'prefijo_match'       => null,
                'en_catalogo'         => false,
            ];
        }
        if ($mayor === '0125' || $mayor === '0105') {
            return [
                'tipo_cuenta'         => 'CUENTA_PUENTE',
                'naturaleza_intercia' => 'PUENTE_OTROS',
                'prefijo_match'       => null,
                'en_catalogo'         => false,
            ];
        }

        return [
            'tipo_cuenta'         => 'OTROS',
            'naturaleza_intercia' => 'PUENTE_OTROS',
            'prefijo_match'       => null,
            'en_catalogo'         => false,
        ];
    }

    /**
     * Determina la empresa canónica del catálogo a la que pertenece la balanza origen.
     */
    private function resolverEmpresaOrigen(array $balanza, array $catalogo): ?array
    {
        $empId = $balanza['empresa_id'] ?? null;
        if ($empId !== null && isset($catalogo['empresas_por_ub_id'][(int) $empId])) {
            return $catalogo['empresas_por_ub_id'][(int) $empId];
        }

        $candidatos = array_filter([
            (string) ($balanza['empresa_razon'] ?? ''),
            (string) ($balanza['unidad_nombre'] ?? ''),
        ]);

        foreach ($candidatos as $texto) {
            $match = $this->buscarCoincidenciaEnCatalogo($texto, '', $catalogo);
            if ($match !== null && isset($catalogo['empresas_por_id'][$match['intercia_empresa_id']])) {
                return $catalogo['empresas_por_id'][$match['intercia_empresa_id']];
            }
        }

        return null;
    }

    /**
     * Escanea ramas intercompañías estándar buscando cuentas que no empataron con el catálogo.
     */
    private function detectarCuentasSinHomologar(
        array $filasOrdenadas,
        array $cuentasMatchedPrefijos,
        array $balanza,
        string $origenNombreCanonico,
        array $tiposCuenta
    ): array {
        $alertas = [];

        foreach ($filasOrdenadas as $fila) {
            $cta = $fila['cuenta_contable'];
            if (isset($cuentasMatchedPrefijos[$cta])) {
                continue;
            }

            $esRamaIntercia = false;
            foreach (self::RAMAS_INTERCIAS_ALERTA as $prefijoRama => $nivelEsperado) {
                if (str_starts_with($cta, $prefijoRama) && $fila['nivel'] === $nivelEsperado) {
                    $esRamaIntercia = true;
                    break;
                }
            }

            if (!$esRamaIntercia) {
                continue;
            }

            $clasif = $this->clasificarCuenta($cta, $fila['cuenta_raw'], $tiposCuenta);

            $alertas[] = [
                'unidad_operativa_id'     => $balanza['unidad_operativa_id'],
                'empresa_origen'          => $balanza['unidad_nombre'],
                'empresa_origen_canonica' => $origenNombreCanonico,
                'cuenta_contable'         => $cta,
                'descripcion_balanza'     => $fila['descripcion'],
                'nombre_normalizado'      => self::normalizarTexto($fila['descripcion']),
                'tipo_cuenta'             => $clasif['tipo_cuenta'],
                'saldo_inicial'           => $fila['saldo_inicial'],
                'cargos'                  => $fila['cargos'],
                'abonos'                  => $fila['abonos'],
                'saldo_final'             => $fila['saldo_final'],
            ];
        }

        return $alertas;
    }

    /**
     * Construye la tabla de Conciliación Espejo (Empresa A vs Empresa B).
     */
    private function construirConciliacionPares(
        array $coincidencias,
        array $canonicasSincronizadas,
        ?int $unidadFiltroId,
        ?int $interciaFiltroId,
        array $empresasSincronizadas
    ): array {
        // Si filtraron por una unidad específica, identificar su nombre/id canónico para filtrar pares relevantes
        $origenFiltradoInterciaId = null;
        if ($unidadFiltroId !== null) {
            foreach ($empresasSincronizadas as $es) {
                if ((int) $es['unidad_operativa_id'] === $unidadFiltroId) {
                    $origenFiltradoInterciaId = $es['intercia_empresa_id'];
                    break;
                }
            }
        }

        $pares = [];

        foreach ($coincidencias as $c) {
            $origId = $c['empresa_origen_intercia_id'];
            $origNom = $c['empresa_origen_canonica'];
            $destId = (int) $c['intercia_empresa_id'];
            $destNom = $c['empresa_destino_canonica'];

            $claveA = $origId !== null ? "ID:{$origId}" : "TXT:{$origNom}";
            $claveB = "ID:{$destId}";

            // Orden determinístico para el par
            if (strcmp($claveA, $claveB) <= 0) {
                $parKey = "{$claveA}__{$claveB}";
                $lado = 'A';
                $aId = $origId;
                $aNom = $origNom;
                $bId = $destId;
                $bNom = $destNom;
            } else {
                $parKey = "{$claveB}__{$claveA}";
                $lado = 'B';
                $aId = $destId;
                $aNom = $destNom;
                $bId = $origId;
                $bNom = $origNom;
            }

            if (!isset($pares[$parKey])) {
                $pares[$parKey] = [
                    'par_key'       => $parKey,
                    'empresa_a_id'  => $aId,
                    'empresa_a'     => $aNom,
                    'a_sincronizada' => $aId !== null && isset($canonicasSincronizadas[$aId]),
                    'empresa_b_id'  => $bId,
                    'empresa_b'     => $bNom,
                    'b_sincronizada' => $bId !== null && isset($canonicasSincronizadas[$bId]),
                    'lado_a'        => $this->plantillaLadoCruce(),
                    'lado_b'        => $this->plantillaLadoCruce(),
                ];
            }

            $keyLado = $lado === 'A' ? 'lado_a' : 'lado_b';
            $pares[$parKey][$keyLado]['total_cuentas']++;
            $pares[$parKey][$keyLado]['saldo_inicial'] += $c['saldo_inicial'];
            $pares[$parKey][$keyLado]['cargos'] += $c['cargos'];
            $pares[$parKey][$keyLado]['abonos'] += $c['abonos'];
            $pares[$parKey][$keyLado]['saldo_final'] += $c['saldo_final'];
            if ($c['naturaleza_intercia'] === 'POR_COBRAR') {
                $pares[$parKey][$keyLado]['por_cobrar_final'] += $c['saldo_final'];
            } elseif ($c['naturaleza_intercia'] === 'POR_PAGAR') {
                $pares[$parKey][$keyLado]['por_pagar_final'] += $c['saldo_final'];
            }

            $pares[$parKey][$keyLado]['cuentas'][] = [
                'cuenta_contable'     => $c['cuenta_contable'],
                'descripcion_balanza' => $c['descripcion_balanza'],
                'tipo_cuenta'         => $c['tipo_cuenta'],
                'en_catalogo_tipo_cta'=> $c['en_catalogo_tipo_cta'],
                'saldo_inicial'       => $c['saldo_inicial'],
                'cargos'              => $c['cargos'],
                'abonos'              => $c['abonos'],
                'saldo_final'         => $c['saldo_final'],
                'subcuentas'          => $c['subcuentas'],
            ];
        }

        $resultado = [];
        foreach ($pares as $par) {
            // Filtrar si el usuario eligió una empresa origen o destino específica
            if ($origenFiltradoInterciaId !== null) {
                if ($par['empresa_a_id'] !== $origenFiltradoInterciaId && $par['empresa_b_id'] !== $origenFiltradoInterciaId) {
                    continue;
                }
            }
            if ($interciaFiltroId !== null) {
                if ($par['empresa_a_id'] !== $interciaFiltroId && $par['empresa_b_id'] !== $interciaFiltroId) {
                    continue;
                }
            }

            foreach (['lado_a', 'lado_b'] as $lk) {
                $par[$lk]['saldo_inicial']    = round($par[$lk]['saldo_inicial'], 2);
                $par[$lk]['cargos']           = round($par[$lk]['cargos'], 2);
                $par[$lk]['abonos']           = round($par[$lk]['abonos'], 2);
                $par[$lk]['saldo_final']      = round($par[$lk]['saldo_final'], 2);
                $par[$lk]['por_cobrar_final'] = round($par[$lk]['por_cobrar_final'], 2);
                $par[$lk]['por_pagar_final']  = round($par[$lk]['por_pagar_final'], 2);
            }

            // En balanza contable: Activo (por cobrar) es +, Pasivo (por pagar) es -.
            // Un cruce perfectamente conciliado suma 0 (ej. +69,391.20 + (-69,391.20) = 0).
            $difSaldoFinal = round($par['lado_a']['saldo_final'] + $par['lado_b']['saldo_final'], 2);
            $movNetoA = $par['lado_a']['cargos'] - $par['lado_a']['abonos'];
            $movNetoB = $par['lado_b']['cargos'] - $par['lado_b']['abonos'];
            $difMovMes = round($movNetoA + $movNetoB, 2);

            if (!$par['a_sincronizada'] || !$par['b_sincronizada']) {
                $estatus = 'SIN_BALANZA_CONTRAPARTE';
            } elseif (abs($difSaldoFinal) <= 0.05) {
                $estatus = 'CONCILIADO';
            } else {
                $estatus = 'DIFERENCIA';
            }

            $par['diferencia_saldo_final'] = $difSaldoFinal;
            $par['diferencia_mov_mes']     = $difMovMes;
            $par['estatus']                = $estatus;

            $resultado[] = $par;
        }

        // Priorizar pares con DIFERENCIA, luego CONCILIADO, luego SIN_BALANZA_CONTRAPARTE
        $pesoEstatus = [
            'DIFERENCIA'              => 1,
            'CONCILIADO'              => 2,
            'SIN_BALANZA_CONTRAPARTE' => 3,
        ];
        usort($resultado, static function (array $x, array $y) use ($pesoEstatus): int {
            $px = $pesoEstatus[$x['estatus']] ?? 9;
            $py = $pesoEstatus[$y['estatus']] ?? 9;
            if ($px !== $py) {
                return $px <=> $py;
            }
            return abs($y['diferencia_saldo_final']) <=> abs($x['diferencia_saldo_final']);
        });

        return $resultado;
    }

    private function plantillaLadoCruce(): array
    {
        return [
            'total_cuentas'    => 0,
            'saldo_inicial'    => 0.0,
            'cargos'           => 0.0,
            'abonos'           => 0.0,
            'saldo_final'      => 0.0,
            'por_cobrar_final' => 0.0,
            'por_pagar_final'  => 0.0,
            'cuentas'          => [],
        ];
    }

    private function construirResumenPorContraparte(array $coincidencias): array
    {
        $grupos = [];
        foreach ($coincidencias as $c) {
            $id = (int) $c['intercia_empresa_id'];
            if (!isset($grupos[$id])) {
                $grupos[$id] = [
                    'intercia_empresa_id' => $id,
                    'empresa_canonica'    => $c['empresa_destino_canonica'],
                    'grupo_negocio'       => $c['grupo_negocio_destino'],
                    'total_cuentas'       => 0,
                    'empresas_origen'     => [],
                    'saldo_inicial'       => 0.0,
                    'cargos'              => 0.0,
                    'abonos'              => 0.0,
                    'saldo_final'         => 0.0,
                    'por_cobrar_final'    => 0.0,
                    'por_pagar_final'     => 0.0,
                ];
            }

            $grupos[$id]['total_cuentas']++;
            $grupos[$id]['empresas_origen'][$c['empresa_origen_canonica']] = true;
            $grupos[$id]['saldo_inicial'] += $c['saldo_inicial'];
            $grupos[$id]['cargos'] += $c['cargos'];
            $grupos[$id]['abonos'] += $c['abonos'];
            $grupos[$id]['saldo_final'] += $c['saldo_final'];

            if ($c['naturaleza_intercia'] === 'POR_COBRAR') {
                $grupos[$id]['por_cobrar_final'] += $c['saldo_final'];
            } elseif ($c['naturaleza_intercia'] === 'POR_PAGAR') {
                $grupos[$id]['por_pagar_final'] += $c['saldo_final'];
            }
        }

        $lista = array_map(static function (array $g): array {
            $g['empresas_origen'] = array_keys($g['empresas_origen']);
            $g['saldo_inicial']    = round($g['saldo_inicial'], 2);
            $g['cargos']           = round($g['cargos'], 2);
            $g['abonos']           = round($g['abonos'], 2);
            $g['saldo_final']      = round($g['saldo_final'], 2);
            $g['por_cobrar_final'] = round($g['por_cobrar_final'], 2);
            $g['por_pagar_final']  = round($g['por_pagar_final'], 2);
            return $g;
        }, array_values($grupos));

        usort($lista, static fn (array $a, array $b): int => abs($b['saldo_final']) <=> abs($a['saldo_final']));

        return $lista;
    }

    private function construirMatrizSaldos(array $coincidencias): array
    {
        $origenes = [];
        $destinos = [];
        $celdas = []; // [origen][destino] => ['saldo_final' => float, 'cargos' => float, 'abonos' => float, 'cuentas' => int]

        foreach ($coincidencias as $c) {
            $orig = $c['empresa_origen_canonica'];
            $dest = $c['empresa_destino_canonica'];
            $origenes[$orig] = true;
            $destinos[$dest] = true;

            if (!isset($celdas[$orig][$dest])) {
                $celdas[$orig][$dest] = [
                    'saldo_final' => 0.0,
                    'cargos'      => 0.0,
                    'abonos'      => 0.0,
                    'cuentas'     => 0,
                ];
            }

            $celdas[$orig][$dest]['saldo_final'] = round($celdas[$orig][$dest]['saldo_final'] + $c['saldo_final'], 2);
            $celdas[$orig][$dest]['cargos']      = round($celdas[$orig][$dest]['cargos'] + $c['cargos'], 2);
            $celdas[$orig][$dest]['abonos']      = round($celdas[$orig][$dest]['abonos'] + $c['abonos'], 2);
            $celdas[$orig][$dest]['cuentas']++;
        }

        $listaOrigenes = array_keys($origenes);
        $listaDestinos = array_keys($destinos);
        sort($listaOrigenes);
        sort($listaDestinos);

        $filas = [];
        foreach ($listaOrigenes as $orig) {
            $valores = [];
            $totalFila = 0.0;
            foreach ($listaDestinos as $dest) {
                $cell = $celdas[$orig][$dest] ?? null;
                $valores[$dest] = $cell;
                if ($cell !== null) {
                    $totalFila += $cell['saldo_final'];
                }
            }
            $filas[] = [
                'empresa_origen' => $orig,
                'valores'        => $valores,
                'total_fila'     => round($totalFila, 2),
            ];
        }

        return [
            'columnas_destino' => $listaDestinos,
            'filas'            => $filas,
        ];
    }

    /**
     * Importa masivamente el catálogo `datos.xlsx` (exportado a CSV con columnas A=Prefijo, B=Tipo Cta, D=Alias, E=Empresa).
     */
    public function importarCatalogoDesdeCsv(string $csvContent): array
    {
        $lineas = preg_split('/\r\n|\r|\n/', trim($csvContent));
        $tiposProcesados = 0;
        $empresasProcesadas = 0;
        $aliasProcesados = 0;

        $natMap = [
            'CLIENTES'      => 'POR_COBRAR',
            'DEUDORES'      => 'POR_COBRAR',
            'PROVEEDORES'   => 'POR_PAGAR',
            'ACREEDORES'    => 'POR_PAGAR',
            'APORTACIONES'  => 'CAPITAL_APORTACIONES',
            'INVERSIONES'   => 'PUENTE_OTROS',
            'CUENTA_PUENTE' => 'PUENTE_OTROS',
            'OTROS'         => 'PUENTE_OTROS',
        ];

        DB::connection('ubos')->transaction(function () use (
            $lineas,
            $natMap,
            &$tiposProcesados,
            &$empresasProcesadas,
            &$aliasProcesados
        ) {
            $cacheEmpresas = CatInterciaEmpresa::all()->keyBy('nombre_normalizado');

            foreach ($lineas as $idx => $linea) {
                if (trim($linea) === '') {
                    continue;
                }
                $cols = str_getcsv($linea);
                $colA = trim((string) ($cols[0] ?? ''));
                $colB = strtoupper(trim((string) ($cols[1] ?? '')));
                $colD = trim((string) ($cols[3] ?? ''));
                $colE = trim((string) ($cols[4] ?? ''));

                if ($idx === 0 && (stripos($colA, 'TIPO') !== false || stripos($colD, 'INTERC') !== false)) {
                    continue;
                }

                // 1. Columnas A y B -> cat_intercias_tipos_cuenta
                if ($colA !== '' && $colB !== '' && isset($natMap[$colB])) {
                    CatInterciaTipoCuenta::updateOrCreate(
                        ['prefijo_cuenta' => $colA],
                        [
                            'tipo_cuenta'         => $colB,
                            'naturaleza_intercia' => $natMap[$colB],
                            'activo'              => true,
                        ]
                    );
                    $tiposProcesados++;
                }

                // 2. Columnas D y E -> cat_intercias_empresas + cat_intercias_alias
                if ($colD !== '' && $colE !== '') {
                    $empNorm = self::normalizarTexto($colE);
                    if ($empNorm === '') {
                        continue;
                    }

                    $empresa = $cacheEmpresas->get($empNorm);
                    if (!$empresa) {
                        $empresa = CatInterciaEmpresa::create([
                            'nombre_canonico'    => $colE,
                            'nombre_normalizado' => $empNorm,
                            'grupo_negocio'      => self::inferirGrupoNegocio($empNorm),
                            'activo'             => true,
                        ]);
                        $cacheEmpresas->put($empNorm, $empresa);
                        $empresasProcesadas++;
                    }

                    $aliasNorm = self::normalizarTexto($colD);
                    if ($aliasNorm === '') {
                        continue;
                    }

                    $soloPrefijo = $aliasNorm === 'APORTACIONES' ? '606,0606,501,502' : '';

                    CatInterciaAlias::updateOrCreate(
                        [
                            'nombre_normalizado'  => $aliasNorm,
                            'solo_prefijo_cuenta' => $soloPrefijo,
                        ],
                        [
                            'intercia_empresa_id' => $empresa->id,
                            'nombre_alias'        => $colD,
                            'activo'              => true,
                        ]
                    );
                    $aliasProcesados++;
                }
            }
        });

        return [
            'tipos_cuenta_procesados' => $tiposProcesados,
            'empresas_creadas'        => $empresasProcesadas,
            'alias_procesados'        => $aliasProcesados,
        ];
    }

    public static function inferirGrupoNegocio(string $nombreNormalizado): string
    {
        foreach (['SONI AUTOMOTRIZ', 'SONI INSURGENTES', 'SONI CAMPESTRE', 'SONI UNIVERSIDAD', 'CORPORATIVO AUTOS', 'LILLE MOTORS'] as $k) {
            if (str_contains($nombreNormalizado, $k)) {
                return 'AUTOS';
            }
        }
        if (str_contains($nombreNormalizado, 'MARIOSAL')) {
            return 'INMOBILIARIA';
        }
        foreach (['HOLSON', 'AGRUPAMIENTO', 'CORPORACION ADMINISTRATIVA', 'MARIO ONATE'] as $k) {
            if (str_contains($nombreNormalizado, $k)) {
                return 'CORPORATIVO';
            }
        }
        return 'GAS';
    }
}
