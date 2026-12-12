<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\CatalogoUnidadesMedidasFactory;

/**
 * Modelo para el catálogo de unidades de medida (Pieza, Litro, Servicio, etc.).
 *
 */
class CatUnidadesMedidas extends Model
{
    use Auditable;
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'nombre',
        'abreviatura',
        'activo'
    ];

    /**
     * Nombre de la tabla
     */
    protected $table = 'com_cat_unidades_medida';
    /**
     * Scope para obtener únicamente unidades de medida activas.
     *
     */
    public function scopeActive ($query) {
        return $query->where('activo', 1);
    }
    /*

     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */
    /**
     * Partidas o detalles de solicitud de compra que utilizan esta unidad de medida.
     *
     */
    public function DetalleSolicitud() {
        return $this->hasMany(DetalleSolicitud::class, 'cat_unidades_medida_id');
    }

}
