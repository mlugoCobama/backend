<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\CatSistemasAutoFactory;

/**
 * Modelo para el catálogo de sistemas mecánicos y automotrices (Motor, Frenos, Transmisión, etc.).
 *
 */
class CatSistemasAuto extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
       'categoria',
       'sistema',
       'descripcion',
       'activo'
    ];

    /**
     * Nombre de la tabla
     */
    protected $table = 'com_catalogo_sistemas_auto';


    /**
     * Solicitudes de compra vinculadas a este sistema automotriz.
     *
     */
    public function SolicitudesCompra(){
        return $this->hasMany(SolicitudesCompra::class);
    }

    /**
     * Subcategorías pertenecientes a este sistema.
     *
     */
    public function subCategorias() {
        return $this->hasMany(CatSubcategorias::class,'com_categoria_id', 'id');
    }
}
