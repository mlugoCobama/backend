<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\DatosPagoProveedorFactory;

/**
 * Modelo para las cuentas bancarias y datos de transferencia de proveedores.
 *
 */
class DatosPagoProveedor extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */

    // protected $primaryKey = 'id';
    // public $timestamps = true;

    protected $fillable = [
        'banco',
        'no_cuenta',
        'clave_interbancaria',
        'beneficiario',
        'proveedor_id',
    ];

    protected $table = 'com_datos_pago_proveedor';


    /**
     * Proveedor propietario de la cuenta bancaria.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function proveedor()
    {
        return $this->belongsTo(Proveedores::class, 'proveedor_id', 'id');
    }




    protected static function newFactory(): DatosPagoProveedorFactory
    {
        //return DatosPagoProveedorFactory::new();
    }
}
