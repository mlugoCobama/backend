<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
// use Modules\Compras\Database\Factories\ProductosFactory;

/**
 * Modelo representativo de refacciones y artículos en el catálogo de productos de compras.
 *
 */
class Productos extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'com_subcategoria_id',
        'clave_interna',
        'cant_default',
        'com_cat_unidad_medida_id',
        'descripcion_planta',
        'descripcion_proveedor',
        'observaciones',
        'activo'
    ];

    protected $table = 'com_productos';

    /**
     * --------------------------------------
     * Relaciones
     * ----------------------------------------
     */

    /**
     * Subcategoría a la que pertenece el producto.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function subCategoria(){
        return $this->belongsTo(CatSubcategorias::class, 'com_subcategoria_id', 'id');
    }

    /**
     * Unidad de medida asignada al producto.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function unidadMedida(){
        return $this->belongsTo(CatUnidadesMedidas::class, 'com_cat_unidad_medida_id', 'id');
    }

    /**
     * Registros de inventario y stock por almacén para este producto.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function almacenProducto(){
        return $this->hasMany(AlmacenProducto::class, 'com_productos_id', 'id');
    }

    /**
     *  ----------------------------------------
     * Scopes
     * ------------------------------------------
     */

    /**
     * Scope para filtrar solo productos activos en catálogo.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeActive ($query) {
        return $query->where('activo', 1);
    }

}
