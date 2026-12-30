<?php

namespace App\Console\Commands;

use App\Exports\FacturasExport;
use App\Mail\ReporteFacturasAgenciasMail;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Comando Artisan para generar los reportes de facturas por agencia
 * y enviarlos agrupados (TO, CC, BCC) según la configuración en base de datos.
 */
class EnviarReporteFacturasAgencias extends Command
{
    /**
     * Firma y opciones del comando.
     *
     * @var string
     */
    protected $signature = 'app:enviar-reporte-facturas-agencias
        {--fecha_inicial= : Fecha inicial del periodo en formato YYYY-MM-DD (opcional)}
        {--fecha_final= : Fecha final del periodo en formato YYYY-MM-DD (opcional)}
        {--periodo= : Periodo mensual en formato YYYY-MM (opcional, alternativa a fecha_inicial/fecha_final)}
        {--formato=excel : Formato de los archivos adjuntos (excel o csv)}
        {--email=* : Correo(s) destinatario(s) opcionales para pruebas (sobrescribe la BD y envía todas las agencias)}';

    /**
     * Descripción del comando.
     *
     * @var string
     */
    protected $description = 'Genera los reportes de facturas de agencias y los envía por correo según la distribución configurada en BD.';

    /**
     * Identificador de este reporte en la tabla rpt_destinatarios.
     */
    private const TIPO_REPORTE = 'facturas_pue_agencias';

    /**
     * Catálogo de las 4 agencias activas a reportar.
     *
     * @var array<int, array{slug: string, nombre: string}>
     */
    private const AGENCIAS = [
        706 => ['slug' => 'renault', 'nombre' => 'Renault'],
        705 => ['slug' => 'nissan_azcapotzalco', 'nombre' => 'Nissan Azcapotzalco'],
        709 => ['slug' => 'nissan_campestre', 'nombre' => 'Nissan Campestre'],
        710 => ['slug' => 'nissan_universidad', 'nombre' => 'Nissan Universidad'],
    ];

    /**
     * Ejecuta el comando.
     *
     * @return int
     */
    public function handle(): int
    {
        $formato = strtolower((string) $this->option('formato'));
        if (!in_array($formato, ['excel', 'csv'], true)) {
            $this->error("Formato inválido '{$formato}'. Usa 'excel' o 'csv'.");
            return self::FAILURE;
        }

        try {
            [$fechaInicial, $fechaFinal, $periodoLabel] = $this->resolverPeriodo();
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        // Obtener grupos de envío: [ ['agencias' => [...], 'to' => [...], 'cc' => [...], 'bcc' => [...]] ]
        $distribucion = $this->obtenerDistribucion();
        if (empty($distribucion)) {
            $this->error('No hay destinatarios activos configurados en BD ni se pasaron correos con --email.');
            return self::FAILURE;
        }

        $agenciasNecesarias = collect($distribucion)
            ->pluck('agencias')
            ->flatten()
            ->unique()
            ->values()
            ->all();

        $this->info("Generando reportes de facturas para el periodo: {$periodoLabel} ({$fechaInicial} al {$fechaFinal})");

        $tempDir = 'temp/reportes_facturas/' . now()->format('Ymd_His') . '_' . Str::random(6);
        $extension = $formato === 'csv' ? 'csv' : 'xlsx';
        $writerType = $formato === 'csv' ? ExcelFormat::CSV : ExcelFormat::XLSX;
        $archivosGenerados = [];
        $huboErrores = false;

        try {
            // Fase 1: Generar cada reporte de forma independiente
            foreach ($agenciasNecesarias as $companiaId) {
                if (!isset(self::AGENCIAS[$companiaId])) {
                    continue;
                }

                $agencia = self::AGENCIAS[$companiaId];
                $fileName = sprintf(
                    'Reporte_Facturas_%s_%s_a_%s.%s',
                    $agencia['slug'],
                    $fechaInicial,
                    $fechaFinal,
                    $extension
                );
                $relativePath = "{$tempDir}/{$fileName}";

                $this->line(" - Generando reporte [{$companiaId}] {$agencia['nombre']}...");

                try {
                    Excel::store(
                        new FacturasExport([$companiaId], (string) $fechaInicial, (string) $fechaFinal),
                        $relativePath,
                        'local',
                        $writerType
                    );

                    $archivosGenerados[$companiaId] = [
                        'id' => $companiaId,
                        'agencia' => $agencia['nombre'],
                        'path' => Storage::disk('local')->path($relativePath),
                        'fileName' => $fileName,
                    ];
                } catch (\Throwable $e) {
                    $huboErrores = true;
                    Log::error("Error al generar reporte [{$companiaId}] {$agencia['nombre']}: " . $e->getMessage(), [
                        'compania_id' => $companiaId,
                        'agencia' => $agencia['nombre'],
                        'fecha_inicial' => $fechaInicial,
                        'fecha_final' => $fechaFinal,
                        'exception' => $e,
                    ]);
                    $this->error("   ✖ Falló la generación de [{$companiaId}] {$agencia['nombre']}: " . $e->getMessage());
                }
            }

            // Si no se pudo generar ningún reporte, no hace nada
            if (empty($archivosGenerados)) {
                $this->error('No se pudo generar ningún reporte. No se enviarán correos.');
                return self::FAILURE;
            }

            $enviados = 0;

            foreach ($distribucion as $envio) {
                $adjuntos = array_values(array_intersect_key(
                    $archivosGenerados,
                    array_flip($envio['agencias'])
                ));

                if (empty($adjuntos)) {
                    $this->warn('Omitiendo envío a ' . implode(', ', $envio['to']) . ': ninguno de sus reportes asignados pudo generarse.');
                    continue;
                }

                try {
                    $nombresAgencias = implode(', ', array_column($adjuntos, 'agencia'));
                    $detalleDestinatarios = 'TO: ' . implode(', ', $envio['to']);
                    if (!empty($envio['cc'])) {
                        $detalleDestinatarios .= ' | CC: ' . implode(', ', $envio['cc']);
                    }
                    if (!empty($envio['bcc'])) {
                        $detalleDestinatarios .= ' | BCC: ' . implode(', ', $envio['bcc']);
                    }

                    $this->info("Enviando ({$nombresAgencias}) -> {$detalleDestinatarios}");

                    $mail = Mail::to($envio['to']);

                    if (!empty($envio['cc'])) {
                        $mail->cc($envio['cc']);
                    }

                    if (!empty($envio['bcc'])) {
                        $mail->bcc($envio['bcc']);
                    }

                    $mail->send( new ReporteFacturasAgenciasMail(
                            $adjuntos, $fechaInicial, $fechaFinal, $periodoLabel
                        )
                    );

                    $enviados++;
                } catch (\Throwable $e) {
                    $huboErrores = true;
                    Log::error('Error al enviar reportes de facturas: ' . $e->getMessage(), [
                        'to' => $envio['to'],
                        'cc' => $envio['cc'],
                        'bcc' => $envio['bcc'],
                        'agencias' => $envio['agencias'],
                        'fecha_inicial' => $fechaInicial,
                        'fecha_final' => $fechaFinal,
                        'exception' => $e,
                    ]);
                    $this->error('Falló el envío a ' . implode(', ', $envio['to']) . ': ' . $e->getMessage());
                }
            }

            $this->info(
                'Proceso finalizado. Reportes generados: ' . count($archivosGenerados) . '/' . count($agenciasNecesarias) .
                ". Correos enviados: {$enviados}/" . count($distribucion) . '.'
            );

            return $huboErrores ? self::FAILURE : self::SUCCESS;
        } finally {
            Storage::disk('local')->deleteDirectory($tempDir);
        }
    }

    /**
     * Retorna los envíos configurados en BD (1 fila = 1 correo).
     *
     */
    private function obtenerDistribucion(): array
    {
        $todasLasAgencias = array_keys(self::AGENCIAS);
        $emailsOption = array_values(array_filter((array) $this->option('email')));

        if (!empty($emailsOption)) {
            return [[
                'agencias' => $todasLasAgencias,
                'to' => $emailsOption,
                'cc' => [],
                'bcc' => [],
            ]];
        }

        $registros = DB::table('rpt_destinatarios')
            ->select('companias', 'para', 'cc', 'bcc')
            ->where('tipo_reporte', self::TIPO_REPORTE)
            ->where('activo', true)
            ->get();

        $distribucion = [];

        foreach ($registros as $fila) {
            $to = $this->parsearCorreos($fila->para);
            if (empty($to)) {
                continue;
            }

            $companiasRaw = trim((string) $fila->companias);
            if ($companiasRaw === '*' || $companiasRaw === '0') {
                $agencias = $todasLasAgencias;
            } else {
                $agencias = collect(explode(',', $companiasRaw))
                    ->map(fn ($id) => (int) trim($id))
                    ->filter(fn ($id) => isset(self::AGENCIAS[$id]))
                    ->unique()->values()->all();
            }

            if (empty($agencias)) {
                continue;
            }

            $distribucion[] = [
                'agencias' => $agencias,
                'to' => $to,
                'cc' => $this->parsearCorreos($fila->cc),
                'bcc' => $this->parsearCorreos($fila->bcc),
            ];
        }

        return $distribucion;
    }

    /**
     * Convierte una cadena de correos separados por coma en un arreglo limpio.
     *
     */
    private function parsearCorreos(?string $valor): array
    {
        if (empty($valor)) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $valor))
        ));
    }

    /**
     * Resuelve el rango de fechas del periodo a consultar.
     *
     * Regla automática (cuando no se especifica periodo):
     * - Si el día actual del mes está dentro de los primeros 5 días (día <= 5): consulta el mes anterior completo.
     * - Si el día actual es mayor a 5: consulta del día 1 del mes actual hasta la fecha de hoy.
     *
     * @return array{0: string, 1: string, 2: string} [fechaInicial, fechaFinal, periodoLabel]
     */
    private function resolverPeriodo(): array
    {
        $fechaInicialOpt = $this->option('fecha_inicial');
        $fechaFinalOpt = $this->option('fecha_final');
        $periodoOpt = $this->option('periodo');

        if ($fechaInicialOpt || $fechaFinalOpt) {
            if (!$fechaInicialOpt || !$fechaFinalOpt) {
                throw new \InvalidArgumentException('Debes especificar tanto --fecha_inicial como --fecha_final.');
            }

            $inicio = $this->parsearFecha($fechaInicialOpt, 'fecha_inicial');
            $fin = $this->parsearFecha($fechaFinalOpt, 'fecha_final');

            if ($inicio->gt($fin)) {
                throw new \InvalidArgumentException('La fecha_inicial no puede ser mayor que la fecha_final.');
            }

            $label = "{$inicio->format('Y-m-d')} al {$fin->format('Y-m-d')}";
            return [$inicio->format('Y-m-d'), $fin->format('Y-m-d'), $label];
        }

        if ($periodoOpt) {
            try {
                $base = Carbon::createFromFormat('Y-m', $periodoOpt)->startOfMonth();
            } catch (\Throwable $e) {
                throw new \InvalidArgumentException("Formato de --periodo inválido '{$periodoOpt}'. Usa YYYY-MM (ej. 2026-11).");
            }

            $inicio = $base->copy()->startOfMonth();
            $fin = $base->copy()->endOfMonth();
            $label = ucfirst($inicio->locale('es')->translatedFormat('F Y'));

            return [(string) $inicio->format('Y-m-d'), (string) $fin->format('Y-m-d'), $label];
        }

        $hoy = Carbon::now();

        if ($hoy->day <= 5) {
            $mesAnterior = $hoy->copy()->subMonthNoOverflow();
            $inicio = $mesAnterior->copy()->startOfMonth();
            $fin = $mesAnterior->copy()->endOfMonth();
        } else {
            $inicio = $hoy->copy()->startOfMonth();
            $fin = $hoy->copy();
        }

        $label = ucfirst($inicio->locale('es')->translatedFormat('F Y'));

        return [(string) $inicio->format('Y-m-d'), (string) $fin->format('Y-m-d'), $label];
    }

    /**
     * Valida y convierte una cadena YYYY-MM-DD a instancia de Carbon.
     *
     * @param string $valor
     * @param string $campo
     * @return Carbon
     */
    private function parsearFecha(string $valor, string $campo): Carbon
    {
        try {
            $fecha = Carbon::createFromFormat('Y-m-d', $valor);
            if (!$fecha || $fecha->format('Y-m-d') !== $valor) {
                throw new \InvalidArgumentException();
            }
            return $fecha;
        } catch (\Throwable $e) {
            throw new \InvalidArgumentException("Formato de --{$campo} inválido '{$valor}'. Usa YYYY-MM-DD.");
        }
    }
}
