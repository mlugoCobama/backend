<?php

namespace Modules\Compras\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use App\Enums\Pagos\EstatusCorte;

/**
 * Resource para transformar un corte de pago junto con sus firmas y detalles homologados.
 */
class PagCorteResource extends JsonResource
{
    private static array $empresasCache = [];
    /**
     * Transforma el corte de pago en un arreglo.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $nameEmpresa = $this->setEmpresaName($this->empresa);
        return [
            'id'                          => $this->id,
            'folio_corte'                 => $this->folio_corte,
            'empresa'                     => $nameEmpresa,
            'fecha_elaboracion'           => $this->fecha_elaboracion?->format('Y-m-d'),
            'fecha_programada_pago'       => $this->fecha_programada_pago?->format('Y-m-d'),
            'institucion_financiera_pago' => $this->institucion_financiera_pago,
            'cuenta_contable_pago'        => $this->cuenta_contable_pago,
            'monto_total'                 => (float) $this->monto_total,
            'estatus_id'                  => $this->estatus?->value,
            'estatus'                     => $this->estatus?->label() ?? 'DESCONOCIDO',
            'observaciones_tesoreria'     => $this->observaciones_tesoreria,
            'solicita'                    => $this->whenLoaded('solicita'),
            'aplico'                      => $this->whenLoaded('aplico'),
            'reviso'                      => $this->whenLoaded('reviso'),
            'autorizo'                    => $this->whenLoaded('autorizo'),
            'detalles'                    => PagCorteDetalleResource::collection($this->whenLoaded('detalles')),
            'created_at'                  => $this->created_at?->toIso8601String(),
            'updated_at'                  => $this->updated_at?->toIso8601String(),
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
