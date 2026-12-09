<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\ExpedientesProveedoresFactory;

/**
 * Modelo para el repositorio de expedientes y documentación legal/fiscal de proveedores.
 *
 */
class ExpedientesProveedores extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'constancia_fiscal',
        'ine',
        'comprobante_domicilio',
        'estado_cuenta',
        'acta_constitutiva',
        'proveedores_id',
        'poder_notarial'
    ];
    /**
     * Nombre de la tabla
     */
    protected $table = 'com_expedientes_proveedor';
    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */
    /**
     * Proveedor al que pertenece el expediente.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function Datos() {
        return $this->hasMany(Proveedores::class);
    }

    // protected static function newFactory(): ExpedientesProveedoresFactory
    // {
    //     //return ExpedientesProveedoresFactory::new();
    // }
}
