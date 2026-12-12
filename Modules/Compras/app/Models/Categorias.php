<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\CategoriasFactory;

/**
 * Modelo de categorías generales de productos y proveedores.
 *
 */
class Categorias extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'nombre',
        'descripcion',
    ];

    protected $table = 'com_categorias';

    /**
     * Productos de proveedores clasificados bajo esta categoría.
     *
     */
    public function productos(){
        return $this->hasMany(ProveedorProducto::class, 'categoria_id',  'id');
    }

    protected static function newFactory(): CategoriasFactory
    {
        //return CategoriasFactory::new();
    }
}
