<?php

namespace App\Console\Commands;

use Modules\Ubos\Models\Empresa;
use Modules\Ubos\Models\PeriodoMensual;
use Modules\Ubos\Models\UnidadOperativa;
use Modules\Ubos\Services\BalanzaImportService;
use Modules\Ubos\Services\UboCalculatorService;
use Illuminate\Support\Collection;
use Throwable;

use Illuminate\Console\Command;

class SincronizarBalanzaAnual extends Command
{
    /**
     * Nombre y firma del comando Artisan.
     *
     * Ejemplos de uso:
     *   php artisan ubo:sincronizar-balanza-anual 2025 --empresa=1
     *   php artisan ubo:sincronizar-balanza-anual 2025 --unidad=PLANTA_01
     *   php artisan ubo:sincronizar-balanza-anual 2025 --todas
     *   php artisan ubo:sincronizar-balanza-anual 2026 --empresa=12 --mes-inicio=1 --mes-fin=10
     */
    protected $signature = 'ubo:sincronizar-balanza-anual
                            {anio? : Año (ejercicio) a sincronizar, ej. 2025 o 2026}
                            {--empresa= : ID o código de la Empresa a sincronizar}
                            {--unidad= : ID o código de una Unidad Operativa (Planta) específica}
                            {--a3-empresa= : ID de empresa en A3 (opcional, por defecto se toma del código o empresa_id)}
                            {--consolidado= : Valor para grupoParams en a3web.co_com_balanza_comprobacion (opcional, por defecto se lee de BD)}
                            {--todas : Sincronizar todas las empresas / unidades operativas activas}
                            {--mes-inicio=1 : Mes inicial a sincronizar (1 al 12)}
                            {--mes-fin=12 : Mes final a sincronizar (1 al 12)}
                            {--cuenta-inicial=0000-0000-0000-0000-0000 : Cuenta inicial para A3}
                            {--cuenta-final=9999-9999-9999-9999-9999 : Cuenta final para A3}
                            {--nivel=5 : Nivel máximo de desglose de cuentas en A3}';

    protected $description = 'Sincroniza desde A3 los 12 meses de balanza de un año por empresa/planta, actualiza cédulas y genera el histórico UBO.';

    private const NOMBRES_MESES = [
        1  => 'Enero',
        2  => 'Febrero',
        3  => 'Marzo',
        4  => 'Abril',
        5  => 'Mayo',
        6  => 'Junio',
        7  => 'Julio',
        8  => 'Agosto',
        9  => 'Septiembre',
        10 => 'Octubre',
        11 => 'Noviembre',
        12 => 'Diciembre',
    ];

    public function handle(BalanzaImportService $balanzaService, UboCalculatorService $calculatorService): int
    {
        $anioInput = $this->argument('anio') ?? $this->ask('¿Qué año (ejercicio) deseas sincronizar?', (string) date('Y'));
        $anio      = (int) $anioInput;

        if ($anio < 2000 || $anio > 2100) {
            $this->error("El año '{$anioInput}' no es válido. Debe estar entre 2000 y 2100.");
            return self::FAILURE;
        }

        $mesInicio = max(1, min(12, (int) $this->option('mes-inicio')));
        $mesFin    = max(1, min(12, (int) $this->option('mes-fin')));

        if ($mesInicio > $mesFin) {
            $this->error("El mes inicial ({$mesInicio}) no puede ser mayor al mes final ({$mesFin}).");
            return self::FAILURE;
        }

        $cuentaInicial     = (string) $this->option('cuenta-inicial');
        $cuentaFinal       = (string) $this->option('cuenta-final');
        $nivelMaximo       = (int) $this->option('nivel');
        $a3EmpresaOption   = $this->option('a3-empresa') !== null && $this->option('a3-empresa') !== ''
            ? (int) $this->option('a3-empresa')
            : null;
        $consolidadoOption = $this->option('consolidado') !== null && trim((string) $this->option('consolidado')) !== ''
            ? trim((string) $this->option('consolidado'))
            : null;

        $unidades = $this->resolverUnidadesOperativas();

        if ($unidades->isEmpty()) {
            $this->warn('No se encontraron unidades operativas / empresas para sincronizar con los criterios indicados.');
            return self::FAILURE;
        }

        $this->info("======================================================================");
        $this->info(" SINCRONIZACIÓN HISTÓRICA DE BALANZA ANUAL ({$anio})");
        $this->info(" Meses: " . self::NOMBRES_MESES[$mesInicio] . " ({$mesInicio}) a " . self::NOMBRES_MESES[$mesFin] . " ({$mesFin})");
        $this->info(" Unidades Operativas a procesar: {$unidades->count()}");
        $this->info("======================================================================");

        $resumenFilas = [];
        $erroresTotales = 0;

        /** @var UnidadOperativa $unidad */
        foreach ($unidades as $unidad) {
            $unidad->loadMissing('empresa');
            $empresaA3Id      = $balanzaService->resolverEmpresaA3Id($unidad, $a3EmpresaOption);
            $grupoConsolidado = $balanzaService->resolverGrupoConsolidado($unidad, $consolidadoOption);
            $origenA3Etiqueta = $grupoConsolidado !== null
                ? "GRUPO: {$grupoConsolidado}"
                : (string) $empresaA3Id;
            $nombreEmpresa = $unidad->empresa->razon_social ?? 'Sin Empresa';

            $this->newLine();
            $this->components->twoColumnDetail(
                "<fg=cyan;options=bold>{$unidad->nombre}</> (Código: {$unidad->codigo} | Empresa: {$nombreEmpresa})",
                $grupoConsolidado !== null
                    ? "CONSOLIDADA | Grupo A3: <fg=magenta;options=bold>{$grupoConsolidado}</>"
                    : "INDIVIDUAL | ID Empresa A3: <fg=yellow;options=bold>{$empresaA3Id}</>"
            );

            $totalMeses = ($mesFin - $mesInicio) + 1;
            $bar = $this->output->createProgressBar($totalMeses);
            $bar->setFormat(' %current%/%max% [%bar%] %percent:3s%% -- %message%');
            $bar->setMessage('Iniciando...');
            $bar->start();

            $mesesExitosos = 0;

            for ($mes = $mesInicio; $mes <= $mesFin; $mes++) {
                $nombreMes = self::NOMBRES_MESES[$mes] ?? "Mes {$mes}";
                $bar->setMessage("Sincronizando {$nombreMes} {$anio}...");

                $inicio = microtime(true);

                try {
                    $periodo = PeriodoMensual::firstOrCreate(
                        [
                            'unidad_operativa_id' => $unidad->id,
                            'anio'                => $anio,
                            'mes'                 => $mes,
                        ],
                        [
                            'giro_id'              => $unidad->giro_id ?? 1,
                            'dias_habiles'         => 26,
                            'precio_publico_c_iva' => 0,
                            'estatus'              => 'ABIERTO',
                        ]
                    );

                    // Sincronizamos balanza y cédulas sin recalcular el snapshot en cada iteración;
                    // el recálculo anual completo (Enero..Diciembre) se ejecuta al concluir los meses de la planta.
                    $cuentasImportadas = $balanzaService->sincronizarDesdeA3(
                        $periodo,
                        $empresaA3Id,
                        $cuentaInicial,
                        $cuentaFinal,
                        $nivelMaximo,
                        false,
                        $grupoConsolidado
                    );

                    $duracionMs = round((microtime(true) - $inicio) * 1000);
                    $mesesExitosos++;

                    $resumenFilas[] = [
                        $unidad->codigo,
                        $unidad->nombre,
                        $origenA3Etiqueta,
                        sprintf('%02d - %s', $mes, $nombreMes),
                        number_format($cuentasImportadas),
                        $cuentasImportadas > 0 ? 'OK' : 'SIN MOVIMIENTOS',
                        "{$duracionMs} ms",
                    ];
                } catch (Throwable $e) {
                    $erroresTotales++;
                    $duracionMs = round((microtime(true) - $inicio) * 1000);

                    $resumenFilas[] = [
                        $unidad->codigo,
                        $unidad->nombre,
                        $origenA3Etiqueta,
                        sprintf('%02d - %s', $mes, $nombreMes),
                        '0',
                        'ERROR: ' . mb_strimwidth($e->getMessage(), 0, 55, '...'),
                        "{$duracionMs} ms",
                    ];
                }

                $bar->advance();
            }

            // Recalcular toda la cascada UBO y el Acumulado YTD del año para esta planta en un solo paso
            if ($mesesExitosos > 0) {
                $bar->setMessage("Recalculando cascada UBO y acumulado YTD ({$anio})...");
                try {
                    $calculatorService->recalcularDesdeMes($unidad->id, $anio, 1);
                } catch (Throwable $e) {
                    $erroresTotales++;
                    $this->newLine();
                    $this->error("Error al recalcular UBO anual de {$unidad->nombre}: {$e->getMessage()}");
                }
            }

            $bar->setMessage('Completado');
            $bar->finish();
            $this->newLine();
        }

        $this->newLine();
        $this->table(
            ['Código', 'Unidad Operativa', 'ID A3 / Grupo', 'Mes', 'Cuentas', 'Estatus', 'Tiempo'],
            $resumenFilas
        );

        if ($erroresTotales > 0) {
            $this->warn("Proceso finalizado con {$erroresTotales} error(es). Revisa la tabla de resultados.");
            return self::FAILURE;
        }

        $this->info("Sincronización anual {$anio} completada exitosamente. El histórico de balanza, cédulas y snapshots UBO está listo para consulta.");
        return self::SUCCESS;
    }

    /**
     * Determina qué Unidades Operativas deben procesarse según las opciones `--unidad`, `--empresa` o `--todas`.
     *
     * @return Collection<int, UnidadOperativa>
     */
    private function resolverUnidadesOperativas(): Collection
    {
        $unidadOption  = $this->option('unidad');
        $empresaOption = $this->option('empresa');
        $todasOption   = (bool) $this->option('todas');

        // 1. Filtro por Unidad Operativa específica (--unidad=ID o CODIGO)
        if ($unidadOption !== null && $unidadOption !== '') {
            return UnidadOperativa::with('empresa')
                ->where('id', $unidadOption)
                ->orWhere('codigo', $unidadOption)
                ->orderBy('orden_consolidado')
                ->get();
        }

        // 2. Filtro por Empresa (--empresa=ID o CODIGO de empresas, con fallback a unidades_operativas)
        if ($empresaOption !== null && $empresaOption !== '') {
            $empresa = Empresa::where('id', $empresaOption)
                ->orWhere('codigo', $empresaOption)
                ->first();

            if ($empresa) {
                return UnidadOperativa::with('empresa')
                    ->where('empresa_id', $empresa->id)
                    ->where('activo', true)
                    ->orderBy('orden_consolidado')
                    ->get();
            }

            // Fallback: si el usuario pasó el código o ID de la Unidad Operativa en --empresa
            return UnidadOperativa::with('empresa')
                ->where('empresa_id', $empresaOption)
                ->orWhere('codigo', $empresaOption)
                ->orWhere('id', $empresaOption)
                ->orderBy('orden_consolidado')
                ->get();
        }

        // 3. Opción --todas: todas las unidades operativas activas
        if ($todasOption) {
            return UnidadOperativa::with('empresa')
                ->where('activo', true)
                ->orderBy('orden_consolidado')
                ->get();
        }

        // 4. Modo interactivo si no se especificó ninguna bandera
        $unidadesActivas = UnidadOperativa::with('empresa')
            ->where('activo', true)
            ->orderBy('orden_consolidado')
            ->get();

        if ($unidadesActivas->isEmpty()) {
            return collect();
        }

        $opciones = ['TODAS' => 'Sincronizar TODAS las empresas / unidades operativas activas'];
        foreach ($unidadesActivas as $u) {
            $empNombre = $u->empresa->razon_social ?? "Empresa #{$u->empresa_id}";
            $opciones[(string) $u->id] = "[{$u->codigo}] {$u->nombre} ({$empNombre})";
        }

        $seleccion = $this->choice(
            'Selecciona la empresa / unidad operativa a sincronizar',
            $opciones,
            'TODAS'
        );

        if ($seleccion === 'TODAS' || $seleccion === $opciones['TODAS']) {
            return $unidadesActivas;
        }

        // Extraer el ID si choice() devuelve la clave o la etiqueta
        $unidadElegida = $unidadesActivas->first(function (UnidadOperativa $u) use ($seleccion, $opciones) {
            return (string) $u->id === (string) $seleccion
                || ($opciones[(string) $u->id] ?? '') === $seleccion;
        });

        return $unidadElegida ? collect([$unidadElegida]) : collect();
    }
}
