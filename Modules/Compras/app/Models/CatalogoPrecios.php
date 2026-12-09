<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
// use Modules\Compras\Database\Factories\CatalogoPreciosFactory;

/**
 * Modelo para listas y convenios de precios por proveedor y producto.
 *
 */
class CatalogoPrecios extends Model
{
    use HasFactory;
    use Auditable;

    protected $table = 'com_catalogo_precios';
    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'com_productos_id',
        'com_proveedores_id',
        'precio',
        'dias_entrega',
        'ultima_actualizacion'
    ];


    /**
     * Proveedor asociado al precio cotizado.
     *
     */
    public function proveedor(){
        return $this->belongsTo(Proveedores::class, 'com_proveedores_id', 'id');
    }
}
