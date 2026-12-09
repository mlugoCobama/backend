<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\CotizacionesProveedoresFactory;

/**
 * Modelo representativo de la relación entre una cotización y las propuestas de cada proveedor.
 *
 */
class CotizacionesProveedores extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'proveedores_id',
        'cotizaciones_id',
        'ruta',
        'seleccionado',
        'autorizado',
        'compras',
        'contacto_id',
        'auto_admin',
        'auto_gg',
        'observaciones'
    ];
    /**
     * Nombre de la tabla
     */
    protected $table = 'com_cotizaciones_proveedores';
    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */
    /**
     * Datos del proveedor que cotizó.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function datos_proveedor(){
        return $this->belongsTo(Proveedores::class,'proveedores_id' ,'id');
    }

    //relaciones test
    public function proveedores_id(){
        return $this->belongsTo(Proveedores::class,'proveedores_id' ,'id');
    }

    /**
     * Partidas o detalles cotizados por el proveedor.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function detalles(){
        return $this->hasMany(DetallesCotizacion::class,'cotizaciones_proveedores_proveedores_id' ,'id');
    }


    /**
     * Cotización general a la que pertenece esta propuesta.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function DatosCotizacion(){
        return $this->belongsTo(Cotizaciones::class, 'cotizaciones_id', 'id');
    }

    /**
     * Detalles de cotización del proveedor.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function DetallesCotizacion(){
        return $this->hasMany(DetallesCotizacion::class, 'cotizaciones_proveedores_proveedores_id', 'id');
    }

    protected static function newFactory()
    {
        //return CotizacionesProveedoresFactory::new();
    }

    /**
     * Scope para filtrar solo propuestas seleccionadas / ganadoras.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeSeleccionado ($query) {
        return $query->where('seleccionado', 1);
    }
}
