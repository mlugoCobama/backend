<?php

namespace Modules\Compras\Transformers;

use Dom\Comment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CotizacionesResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        return[
            'id'=>$this->id,
            'folio'=>$this->folio ?? null,
            'fecha'=>$this->fecha ?? null,
            'consideraciones'=>$this->consideraciones,
            'solicitudes_compra_id'=>$this->solicitudes_compra_id,
            'comentarios' => ComentariosCotizacionResource::collection($this->whenLoaded('comentarios'))
            // 'SolicitudCompra'=> new SolicitudesComprasResource($this->SolicitudCompra)
        ];
    }
}
