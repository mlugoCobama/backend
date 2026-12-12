<?php

namespace Modules\Compras\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Modules\Compras\Models\PagObligacion;

class RequisicionPagoResource extends JsonResource
{

    private static $empresasCache = [];
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        $nombreEmpresa = $this->setEmpresaName($this->empresa);
        $modoPago = $this->modo_pago ?? $this->metodo_pago ?? null;
        $observaciones = $this->observaciones
            ?? ($this->resource instanceof PagObligacion ? $this->ultimoComentario?->comentario : null)
            ?? '';

        return [
            'seleccionado' => $this->active ?? false,
            'id' => $this->id ?? null,
            'descripcion' => $this->descripcion,
            'origen' => $this->origen_folio ?? null,
            'cuentaContable' => $this->cuenta_contable ?? '',
            'empresa' => $nombreEmpresa,
            'rfcProveedor' => $this->rfc_proveedor ?? $this->rfc_beneficiario ?? null,
            'beneficiario' => $this->beneficiario == 'BENEFICIARIO PENDIENTE' ? $this->proveedor->nombre : $this->beneficiario,
            'banco' => $this->banco,
            'tipoComprobante' => $this->tipo_folio_comprobante ?? 'Pendiente',
            'folio' => $this->tipo_folio_comprobante,
            'cuenta' => $this->cuenta ?? $this->cuenta_clabe ?? $this->linea_captura ?? null,
            'valorFactura' => isset($this->valor_factura)
                ? (float) $this->valor_factura
                : (isset($this->monto_total) ? (float) $this->monto_total : 0.0),
            'metodoPago' => $modoPago == 2 ? 'PPD' : 'PUE',
            'observaciones' => $observaciones,
            'estatus' => $this->estatus
        ];
    }

    private function setEmpresaName($intercompania)
    {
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
