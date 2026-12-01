<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\ProveedoresFactory;
use Modules\Ucoip\Models\Servicio;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Class Proveedores
 *
 * Modelo que representa el catálogo oficial de Proveedores (comerciales y corporativos).
 * Almacena datos fiscales, condiciones de crédito, catálogo de precios adjunto,
 * contactos zonales y expedientes digitales.
 *
 */
class Proveedores extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * Atributos asignables de forma masiva.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'id',
        'nombre',
        'rfc',
        'contacto',
        'telefono',
        'localidad',
        'condiciones',
        'servicios',
        'correo',
        'dias_credito',
        'horario_atencion',
        'tiempo_entrega',
        'ti',
        'activo',
        'tipo',
        'catalogo_precios'

    ];

    /**
     * Nombre de la tabla en base de datos.
     *
     * @var string
     */
    protected $table = 'com_proveedores';

    /**
     * Scope para filtrar únicamente proveedores activos.
     *
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('activo', 1);
    }

    /**
     * Scope para filtrar proveedores del giro de Tecnología / TI.
     *
     */
    public function scopeIsTI(Builder $query): Builder
    {
        return $query->where('ti', 1);
    }

    /**
     * Scope para filtrar proveedores de compras generales comerciales (tipo 1).
     *
     */
    public function scopeTipoCompras(Builder $query): Builder
    {
        return $query->where('tipo', 1);
    }

    /**
     * Scope para filtrar proveedores corporativos (tipo 2).
     *
     */
    public function scopeTipoCorporativo(Builder $query): Builder
    {
        return $query->where('tipo', 2);
    }


    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */

    /**
     * Cotizaciones generales vinculadas al proveedor.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function Cotizaciones(): HasMany
    {
        return $this->hasMany(Cotizaciones::class);
    }

    /**
     * Expediente documental (constancia fiscal, comprobante de domicilio, INE, etc.).
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function Expediente(): HasOne
    {
        return $this->hasOne(ExpedientesProveedores::class, 'proveedores_id', 'id');
    }

    /**
     * Relación con las cotizaciones enviadas al proveedor.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function CotizacionesProveedores(): HasMany
    {
        return $this->hasMany(CotizacionesProveedores::class);
    }

    /**
     * Contactos comerciales, zonales y de crédito del proveedor.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function contactos(): HasMany
    {
        return $this->hasMany(ProveedorContacto::class, 'proveedor_id', 'id');
    }

    /**
     * Productos o categorías comerciales asignadas al proveedor.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function productos(): HasMany
    {
        return $this->hasMany(ProveedorProducto::class, 'proveedor_id', 'id');
    }

    /**
     * Cuentas bancarias y CLABEs interbancarias para pago a proveedores.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function datosPago(): HasMany
    {
        return $this->hasMany(DatosPagoProveedor::class, 'proveedor_id', 'id');
    }

    /**
     * Servicios tecnológicos que presta a la organización.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function servicios(): HasMany
    {
        return $this->hasMany(Servicio::class, 'proveedor_id', 'id');
    }
}
