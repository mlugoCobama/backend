<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\CotizacionesFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Class Cotizaciones
 *
 * Modelo que agrupa las ofertas y cotizaciones de proveedores para una Solicitud de Compra.
 *
 */
class Cotizaciones extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * Atributos asignables de forma masiva.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'fecha',
        'folio',
        'consideraciones',
        'solicitudes_compra_id'
    ];

    /**
     * Nombre de la tabla en base de datos.
     *
     * @var string
     */
    protected $table = 'com_cotizaciones';

    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */

    /**
     * Solicitud de compra a la que pertenece la cotización.
     *
     */
    public function SolicitudCompra(): BelongsTo
    {
       return $this->belongsTo(SolicitudesCompra::class, 'solicitudes_compra_id', 'id');
    }

    /**
     * Orden de compra formal generada a partir de la oferta ganadora.
     *
     */
    public function orden_compra(): HasOne
    {
        return $this->hasOne(OrdenCompra::class, 'cotizaciones_id', 'id');
    }

    public function ordenCompra(): HasOne
    {
        return $this->hasOne(OrdenCompra::class, 'cotizaciones_id', 'id');
    }

    /**
     * Ofertas de cada uno de los proveedores invitados a cotizar.
     *
     */
    public function CotizacionesProveedor(): HasMany
    {
        return $this->hasMany(CotizacionesProveedores::class);
    }


    public function comentarios()
    {
        return $this->hasMany(ObservacionCotizacion::class, 'cotizacion_id', 'id');
    }
}
