<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\DetallesCotizacionFactory;

/**
 * Modelo para los precios y montos unitarios de cada partida en la cotización de un proveedor.
 */
class DetallesCotizacion extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'detalle_solicitud_id',
        'importe_unitario',
        'cotizaciones_proveedores_proveedores_id',
    ];
    /**
     * Nombre de la tabla
     */
    protected $table = 'com_detalles_cotizacion';
    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */
    /**
     * Detalle/partida de la solicitud de compra vinculada.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function detalle_solicitud(){
        return $this->belongsTo(DetalleSolicitud::class);
    }

    public function detalleConfirmado(){
        return $this->belongsTo(DetalleSolicitud::class,'detalle_solicitud_id','id')->where('confirmado', 1);
    }

    /**
     * Cotización del proveedor a la que pertenece esta partida cotizada.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function CotizacionesProveedores(){
         return $this->belongsTo(CotizacionesProveedores::class, 'cotizaciones_proveedores_proveedores_id',  'id');
    }

    protected static function newFactory(): DetallesCotizacionFactory
    {
        //return DetallesCotizacionFactory::new();
    }
}
