<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\CatTiposMantenimientoFactory;

/**
 * Modelo para el catálogo de tipos de mantenimiento (Preventivo, Correctivo, Infraestructura).
 *
 */
class CatTiposMantenimiento extends Model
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

    /**
     * Nombre de la tabla
     */
    protected $table = 'com_cat_tipos_mantenimiento';


    /**
     * Solicitudes de compra asociadas a este tipo de mantenimiento.
     *
     */
    public function SolicitudesCompra(){
        return $this->hasMany(SolicitudesCompra::class);
    }
}
