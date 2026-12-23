<?php

namespace Modules\Nissan\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConcentradoResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        $total = round((float) ($this->total ?? 0), 2);
        $porFactura = (float) ($this->por_factura ?? 0.12);
        $comFactura = round($total * $porFactura, 2);
        $descNomina = round((float) ($this->desc_nomina ?? 0), 2);
        $prestaciones = round((float) ($this->prestaciones ?? 0), 2);
        $descCasa = round((float) ($this->desc_c_casa ?? 0), 2);
        $otrosDescuentos = round((float) ($this->otros_descuentos ?? 0), 2);
        $infonavit = round((float) ($this->infonavit ?? 0), 2);
        $nomina = round((float) ($this->nomina ?? 0), 2);
        $descuentos = round($descNomina + $prestaciones + $descCasa + $otrosDescuentos + $infonavit, 2);
        $mDispersar = round($total - $comFactura - $descuentos + $nomina, 2);


        return [
            'id' => $this->id, 
            'tipo_vendedor' => $this->tipo_vendedor ?? 'No definido',
            'nro_vendedor_as' => $this->nro_vendedor_as,
            'agencia' => $this->agencia ?? null,
            'clave' => $this->clave ?? 'D N D',
            'por_factura' => $porFactura,  
            'vendedor' => $this->vendedor, 
            'nuevos' => $this->nuevos, 
            'pend_nuevos' => ($this->nuevos == 0 && $this->pend_nuevos > 0), 
            'seminuevos' => $this->seminuevos, 
            'pend_seminuevos' => ($this->seminuevos == 0 && $this->pend_seminuevos > 0), 
            'financiamiento' => $this->financiamiento, 
            'pend_financiamiento' => ($this->financiamiento == 0 && $this->pend_financiamiento > 0), 
            'accesorios' => $this->accesorios, 
            'pend_accesorios' => ($this->accesorios == 0 && $this->pend_accesorios > 0), 
            'seguros' => $this->seguros, 
            'pend_seguros' => ($this->seguros == 0 && $this->pend_seguros > 0), 
            'toma_unidades' => $this->toma_unidades,
            'pend_toma' => ($this->toma_unidades == 0 && $this->pend_toma > 0),
            'garantia_extendida' => $this->garantia_extendida ?? 0, 
            'seguro_vf3' => $this->seguro_vf3 ?? 0,  
            'unidades_vendidas' => $this->unidades_vendidas ?? 0,  
            'otros' => $this->otros ?? 0, 
            'pend_otros' => $this->otros ? ($this->otros == 0 && $this->pend_otros > 0) : false, 
            'total' => $this->total,
            
            'desc_nomina' => $descNomina,
            'prestaciones' => $prestaciones,
            'comision_factura' => $comFactura,
            'otros_descuentos' => $otrosDescuentos,
            'desc_c_casa' => $descCasa,
            'infonavit' => $infonavit,
            'nomina' => $nomina, 
            'monto_dispersar' => $mDispersar
        ];
    }
}
