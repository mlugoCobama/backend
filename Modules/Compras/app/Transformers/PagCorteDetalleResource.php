<?php

namespace Modules\Compras\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

/**
 * Resource para transformar cada línea de detalle de un corte de pago
 * manteniendo la misma estructura base de RequisicionPagoResource.
 */
class PagCorteDetalleResource extends JsonResource
{
    /** @var array<int|string, string> */
    private static array $empresasCache = [];

    /**
     * Transforma el detalle del corte y su obligación asociada en un arreglo.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $obligacion = $this->obligacion;
        $nombreEmpresa = $obligacion ? $this->setEmpresaName($obligacion->empresa) : null;

        return [
            'seleccionado'       => true,
            'id'                 => $obligacion?->id ?? $this->obligacion_id,
            'detalleId'          => $this->id,
            'descripcion'        => $obligacion?->descripcion,
            'origen'             => $obligacion?->origen_folio,
            'cuentaContable'     => $obligacion?->cuenta_contable ?? '',
            'empresa'            => $nombreEmpresa,
            'rfcProveedor'       => $obligacion?->rfc_beneficiario,
            'beneficiario'       => $obligacion?->beneficiario,
            'banco'              => $obligacion?->banco,
            'tipoComprobante'    => $obligacion?->tipo_folio_comprobante ?? 'Pendiente',
            'folio'              => $obligacion?->tipo_folio_comprobante,
            'cuenta'             => $obligacion?->cuenta_clabe ?? $obligacion?->linea_captura,
            'valorFactura'       => $obligacion ? (float) $obligacion->monto_total : 0.0,
            'saldoPendiente'     => $obligacion ? (float) $obligacion->saldo_pendiente : 0.0,
            'montoAPagar'        => (float) $this->monto_a_pagar,
            'metodoPago'         => ($obligacion?->metodo_pago == 2) ? 'PPD' : 'PUE',
            'observaciones'      => $this->observaciones_pago ?? '',
            'prioridadCorte'     => $this->prioridad_corte?->value,
            'estatusLinea'       => $this->estatus_linea?->value,
            'referenciaBancaria' => $this->referencia_bancaria,
            'fechaPagoReal'      => $this->fecha_pago_real?->format('Y-m-d H:i:s'),
            'recuperable'        => $obligacion?->es_recuperable,
        ];
    }

    /**
     * Resuelve y cachea el nombre de la empresa por número intercompañía.
     *
     * @param int|string|null $intercompania
     * @return string|null
     */
    private function setEmpresaName($intercompania): ?string
    {
        if ($intercompania === null || $intercompania === '') {
            return null;
        }

        if (isset(self::$empresasCache[$intercompania])) {
            return self::$empresasCache[$intercompania];
        }

        $empresas = DB::connection('intranet')->select('CALL SP_GetEmpresas()');

        foreach ($empresas as $empresa) {
            self::$empresasCache[$empresa->intercompania] = $empresa->name;
        }

        return self::$empresasCache[$intercompania] ?? null;
    }
}
