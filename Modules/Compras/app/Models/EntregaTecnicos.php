<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\EntregaTecnicosFactory;

/**
 * Modelo representativo de vales de salida / entrega de refacciones y herramientas a técnicos.
 *
 */
class EntregaTecnicos extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'folio',
        'usuario_entrega',
        'tecnico_id',
        'fecha',
        'empresa',
        'tipo',
        'ruta_formato'
    ];

    protected $table = 'com_entrega_almacen';

    protected static function newFactory(): EntregaTecnicosFactory
    {
        //return EntregaTecnicosFactory::new();
    }


    /**
     * ----------------------------------------
     * Relaciones
     * ----------------------------------------
     */

    /**
     * Movimientos de salida vinculados a esta entrega.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function movimientosEntrega(){
       return $this->hasMany(MovimientosAlmacen::class, 'com_id_entrega_tecnico', 'id');
    }
}
