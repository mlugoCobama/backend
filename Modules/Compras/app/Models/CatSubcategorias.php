<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
// use Modules\Compras\Database\Factories\CatSubcategoriasFactory;

/**
 * Modelo para subcategorías de refacciones y sistemas automotrices.
 *
 */
class CatSubcategorias extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'com_categoria_id',
        'nombre',
        'descripcion'
    ];

    protected $table = 'com_subcategoria';

    /**
     * --------------------------------------
     * Relaciones
     * ----------------------------------------
     */

    /**
     * Sistema automotriz al que pertenece la subcategoría.
     *
     */
    public function categoria(){
       return $this->belongsTo(CatSistemasAuto::class, 'com_categoria_id', 'id');
    }

    /**
     * Productos activos asociados a la subcategoría.
     *
     */
    public function productosActivos(){
       return $this->hasMany(Productos::class, 'com_subcategoria_id', 'id')->where('activo', 1);
    }
}
