<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\MovimientosAlmacenFactory;

/**
 * Modelo representativo del kardex o movimientos de entrada/salida de almacén.
 *
 */
class MovimientosAlmacen extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'cantidad',
        'tipo',
        'observaciones',
        'fecha',
        'com_almacen_id',
        'id_usuario',
        'id_usuario_entrega',
        'com_id_entrega_tecnico',
        'com_almacen_producto_id'
    ];

    protected $table = 'com_movimientos_almacen';

    protected static function newFactory(): MovimientosAlmacenFactory
    {
        //return MovimientosAlmacenFactory::new();
    }

    /**
     * Vale o entrega a técnico donde se despachó el material.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function entregaTecnico(){
        return $this->belongsTo(EntregaTecnicos::class, 'com_id_entrega_tecnico', 'id');
    }

    /**
     * Registro de entrada a almacén al que pertenece este movimiento.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function entrada(){
        return $this->belongsTo(DetalleEntrega::class, 'com_almacen_id', 'id' );
    }

    /**
     * Registro de stock en almacén afectado por este movimiento.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function almacenProducto(){
        return $this->belongsTo(AlmacenProducto::class, 'com_almacen_producto_id', 'id');
    }
}
