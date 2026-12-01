<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\OrdenCompraFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Class OrdenCompra
 *
 * Modelo que representa la Orden de Compra (OC) oficial emitida a un proveedor ganador.
 * Controla folios de compra, condiciones de pago, tiempo de surtido, estatus de entrega y pagos.
 *
 */
class OrdenCompra extends Model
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
        'folio_oc',
        'fecha',
        'entrega',
        'observaciones',
        'razon_cancelacion',
        'estatus',
        'cotizaciones_id',
        'modo_pago',
        'surtido_solcitado',
        'pagado',
        'fecha_entrega',
        'total_orden'
    ];

    /**
     * Nombre de la tabla en base de datos.
     *
     * @var string
     */
    protected $table = 'com_orden_compra';

    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */

    /**
     * Cotización ganadora a partir de la cual se generó la orden de compra.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function cotizacion(): BelongsTo
    {
        return $this->belongsTo(Cotizaciones::class, 'cotizaciones_id', 'id');
    }

    /**
     * Documentos fiscales (facturas XML/PDF, complementos y comprobantes) vinculados a la orden.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function documentos(): HasMany
    {
       return $this->hasMany(DocumentosOrdenesCompra::class);
    }

    /**
     * Acuses de entrega de mercancía generados al recepcionar los bienes en almacén.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function acusesEntrega(): HasMany
    {
        return $this->hasMany(AcuseEntrega::class, 'orden_compra_id', 'id');
    }
}

