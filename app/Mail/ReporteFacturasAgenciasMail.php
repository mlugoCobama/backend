<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/**
 * Correo para el envío de los reportes de facturas por agencia con archivos adjuntos.
 */
class ReporteFacturasAgenciasMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * Lista de archivos generados a adjuntar.
     *
     * @var array<int, array{id: int, agencia: string, path: string, fileName: string}>
     */
    public array $archivos;

    /**
     * Fecha inicial del periodo consultado (YYYY-MM-DD).
     *
     * @var string
     */
    public string $fechaInicial;

    /**
     * Fecha final del periodo consultado (YYYY-MM-DD).
     *
     * @var string
     */
    public string $fechaFinal;

    /**
     * Etiqueta legible del periodo (ej. "Noviembre 2026 (2026-11-01 al 2026-11-30)").
     *
     * @var string
     */
    public string $periodoLabel;

    /**
     * Crea una nueva instancia del correo.
     *
     * @param array<int, array{id: int, agencia: string, path: string, fileName: string}> $archivos
     * @param string $fechaInicial
     * @param string $fechaFinal
     * @param string $periodoLabel
     */
    public function __construct(array $archivos, string $fechaInicial, string $fechaFinal, string $periodoLabel)
    {
        $this->archivos = $archivos;
        $this->fechaInicial = $fechaInicial;
        $this->fechaFinal = $fechaFinal;
        $this->periodoLabel = $periodoLabel;
    }

    /**
     * Construye el mensaje y adjunta cada uno de los reportes generados.
     *
     * @return $this
     */
    public function build()
    {
        $mail = $this->subject('Reporte de Facturas PUES por Agencia - ' . $this->periodoLabel)
            ->markdown('emails.reporte_facturas_agencias')
            ->with([
                'archivos' => $this->archivos,
                'fechaInicial' => $this->fechaInicial,
                'fechaFinal' => $this->fechaFinal,
                'periodoLabel' => $this->periodoLabel,
            ]);

        foreach ($this->archivos as $archivo) {
            if (!empty($archivo['path']) && file_exists($archivo['path'])) {
                $mail->attach($archivo['path'], [
                    'as' => $archivo['fileName'],
                ]);
            }
        }

        return $mail;
    }
}
