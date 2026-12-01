<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\DetalleEntregaFactory;

/**
 * Modelo para las existencias y recepciones de almacén derivadas de una solicitud de compra.
 */
class DetalleEntrega extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'fecha_actualizacion',
        'existencia',
        'cantidad',
        'com_detalle_solicitud_id',
        'codigo_producto',
        'id_usuario'
    ];

    protected $table =  'com_detalle_entrega';
    // protected $table =  'com_almacen';

    protected static function newFactory(): DetalleEntregaFactory
    {
        //return DetalleEntregaFactory::new();
    }

    /**
     * Relaciones
     */

    /**
     * Detalle o partida de la solicitud de compra asociada.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function detalle(){
        return $this->belongsTo(DetalleSolicitud::class, 'com_detalle_solicitud_id', 'id');
    }

    /**
     * Partidas vinculadas.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function movimientos(){
        return $this->hasMany(DetalleSolicitud::class, 'com_detalle_solicitud_id', 'id');
    }

    /**
     * Salidas de material registradas desde este lote de almacén.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function salidas(){
        return $this->hasMany(MovimientosAlmacen::class, 'com_almacen_id', 'id')->where('tipo', 's');
    }


}
