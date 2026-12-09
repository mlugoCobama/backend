<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\ProveedorContactoFactory;

/**
 * Modelo representativo de contactos asignados a cada proveedor.
 *
 */
class ProveedorContacto extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'proveedor_id',
        'nombre',
        'correo',
        'telefono',
        'notas',
    ];

    protected $table = 'com_proveedor_contactos';

    protected static function newFactory(): ProveedorContactoFactory
    {
        //return ProveedorContactoFactory::new();
    }

    /**
     * Proveedor al que pertenece el contacto.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function proveedor() {
        return $this->belongsTo(Proveedores::class,  'id', 'proveedor_id');
    }

    /**
     * Zona geográfica de cobertura asignada a este contacto.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function zona(){
        return $this->hasOne(ProveedorZona::class, 'contacto_id', 'id');
    }
}
