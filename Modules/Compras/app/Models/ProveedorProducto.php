<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\ProveedorProductoFactory;

/**
 * Modelo para productos y servicios específicos ofrecidos por un proveedor.
 *
 */
class ProveedorProducto extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'proveedor_id',
        'categoria_id',
        'nombre',
        'descripcion',
        'unidad',
        'precio_unitario',
        'activo'
    ];

    protected $table = 'com_proveedor_productos';

    protected static function newFactory(): ProveedorProductoFactory
    {
        //return ProveedorProductoFactory::new();
    }

    /**
     * Proveedor que ofrece este producto.
     *
     */
    public function proveedor(){
        return $this->belongsTo(Proveedores::class, 'proveedor_id', 'id');
    }

    /**
     * Categoría a la que pertenece el producto.
     *
     */
    public function categorias(){
        return $this->belongsTo(Categorias::class, 'categoria_id', 'id');
    }

}
