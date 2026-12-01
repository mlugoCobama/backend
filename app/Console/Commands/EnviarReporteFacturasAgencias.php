<?php

namespace App\Console\Commands;

use App\Exports\FacturasExport;
use App\Mail\ReporteFacturasAgenciasMail;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Comando Artisan para generar individualmente los 4 reportes de facturas por agencia
 * y enviarlos por correo electrónico indicando el periodo consultado.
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
        {--email=* : Correo(s) destinatario(s) opcionales para sobrescribir los configurados en código}';

    /**
     * Descripción del comando.
     *
     * @var string
     */
    protected $description = 'Genera individualmente los 4 reportes de facturas de agencias y los envía por correo electrónico.';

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
     * Destinatarios configurados temporalmente en código.
     * TODO: Reemplazar posteriormente por consulta a base de datos para envío individual por agencia.
     *
     * @var array<int, string>
     */
    private const DESTINATARIOS_DEFAULT = [
        'desarrollo_01@combama.com.mx',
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

        $destinatarios = $this->obtenerDestinatarios();
        if (empty($destinatarios)) {
            $this->error('No hay correos destinatarios configurados. Agrega correos en DESTINATARIOS_DEFAULT o pásalos con --email=correo@dominio.com.');
            return self::FAILURE;
        }

        $this->info("Generando reportes de facturas para el periodo: {$periodoLabel} ({$fechaInicial} al {$fechaFinal})");

        $tempDir = 'temp/reportes_facturas/' . now()->format('Ymd_His') . '_' . Str::random(6);
        $extension = $formato === 'csv' ? 'csv' : 'xlsx';
        $writerType = $formato === 'csv' ? ExcelFormat::CSV : ExcelFormat::XLSX;
        $archivosGenerados = [];

        try {
            foreach (self::AGENCIAS as $companiaId => $agencia) {
                $fileName = sprintf(
                    'Reporte_Facturas_%s_%s_a_%s.%s',
                    $agencia['slug'],
                    $fechaInicial,
                    $fechaFinal,
                    $extension
                );
                $relativePath = "{$tempDir}/{$fileName}";

                $this->line(" - Generando reporte [{$companiaId}] {$agencia['nombre']}...");

                Excel::store(
                    new FacturasExport([$companiaId], (string)$fechaInicial, (string)$fechaFinal),
                    $relativePath,
                    'local',
                    $writerType
                );

                $archivosGenerados[] = [
                    'id' => $companiaId,
                    'agencia' => $agencia['nombre'],
                    'path' => Storage::disk('local')->path($relativePath),
                    'fileName' => $fileName,
                ];
            }

            $this->info('Enviando correo con los ' . count($archivosGenerados) . ' reportes adjuntos a: ' . implode(', ', $destinatarios));

            Mail::to($destinatarios)->send(
                new ReporteFacturasAgenciasMail(
                    $archivosGenerados,
                    $fechaInicial,
                    $fechaFinal,
                    $periodoLabel
                )
            );

            $this->info('Reportes generados y enviados correctamente.');
            return self::SUCCESS;
        } catch (\Throwable $e) {
            Log::error('Error al generar o enviar reportes de facturas por agencia: ' . $e->getMessage(), [
                'fecha_inicial' => $fechaInicial,
                'fecha_final' => $fechaFinal,
                'exception' => $e,
            ]);
            $this->error('Ocurrió un error: ' . $e->getMessage());
            return self::FAILURE;
        } finally {
            Storage::disk('local')->deleteDirectory($tempDir);
        }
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

            return [(string) $inicio->format('Y-m-d'),(string) $fin->format('Y-m-d'), $label];
        }

        $hoy = Carbon::now();

        // Regla: dentro de los primeros 5 días del mes se consulta el mes anterior completo.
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

    /**
     * Obtiene la lista de destinatarios desde --email o desde la configuración en código.
     *
     * @return array<int, string>
     */
    private function obtenerDestinatarios(): array
    {
        $emailsOption = array_filter((array) $this->option('email'));
        if (!empty($emailsOption)) {
            return array_values($emailsOption);
        }

        return array_values(array_filter(self::DESTINATARIOS_DEFAULT));
    }
}
