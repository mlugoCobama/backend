<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\DetalleSolicitudFactory;
use Modules\Macro\Models\Almacen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Class DetalleSolicitud
 *
 * Modelo que representa una partida, artículo o servicio individual dentro de una Solicitud de Compra.
 * Vincula el catálogo de unidades de medida, cotizaciones recibidas, registros de almacén y vehículos (en Macro).
 *
 * @property int $id Identificador único de la partida
 * @property float $cantidad Cantidad requerida
 * @property string $descripcion Descripción del bien o servicio solicitado
 * @property string|null $observaciones Notas, especificaciones técnicas o marca solicitada
 * @property string|null $img_referencia Ruta de la imagen de muestra o ficha técnica
 * @property int $confirmado Bandera que indica si el detalle ha sido confirmado (1=Sí, 0=No)
 * @property int $estatus_almacen Estatus de existencia física en almacén (0=Pendiente, 1=Almacenado, 2=Utilizado)
 * @property bool|int $recuperable Indica si el costo de la partida es recuperable
 * @property int|null $com_producto_id ID del producto homologado en el catálogo general
 * @property int $solicitudes_compra_id ID de la solicitud de compra cabecera
 * @property int $cat_unidades_medida_id ID de la unidad de medida
 * @property \Carbon\Carbon|null $created_at Fecha de creación
 * @property \Carbon\Carbon|null $updated_at Fecha de última modificación
 *
 * @package Modules\Compras\Models
 */
class DetalleSolicitud extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * Atributos asignables de forma masiva.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'cantidad',
        'descripcion',
        'observaciones',
        'img_referencia',
        'confirmado',
        'estatus_almacen',
        'recuperable',
        'com_producto_id'
    ];

    /**
     * Nombre de la tabla en base de datos.
     *
     * @var string
     */
    protected $table = 'com_detalle_solicitud';

    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */

    /**
     * Unidad de medida asignada al artículo o servicio.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function unidadMedida(): BelongsTo
    {
        return $this->belongsTo(CatUnidadesMedidas::class, 'cat_unidades_medida_id', 'id');
    }

    /**
     * Cotizaciones recibidas por diferentes proveedores para este artículo.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function DetallesCotizacion(): HasMany
    {
        return $this->hasMany(DetallesCotizacion::class);
    }

    /**
     * Solicitud de compra cabecera a la que pertenece la partida.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function SolicitudCompra(): BelongsTo
    {
        return $this->belongsTo(SolicitudesCompra::class, 'solicitudes_compra_id', 'id');
    }

    /**
     * Asignación del bien hacia un autotanque o vehículo pesado específico.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function DetalleAutotanque(): HasOne
    {
        return $this->hasOne(DetalleAutotanque::class, 'com_detalle_solicitud_id', 'id');
    }

    /**
     * Registro asociado en el almacén de Macro Taller.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function Almacen(): HasOne
    {
        return $this->hasOne(Almacen::class, 'com_detalle_solicitud_id', 'id');
    }

    /**
     * Registro de recepción en almacén general.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function almacenCompras(): HasOne
    {
        return $this->hasOne(DetalleEntrega::class, 'com_detalle_solicitud_id', 'id');
    }

    /**
     * Producto homologado del catálogo general de compras.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function productoCatalogo(): BelongsTo
    {
        return $this->belongsTo(Productos::class, 'com_producto_id', 'id');
    }

    /**
     * Cotización ganadora del proveedor seleccionado para esta partida.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function cotizacionSeleccionada(): HasOne
    {
        return $this->hasOne(
                DetallesCotizacion::class,
                'detalle_solicitud_id',
                'id'
            )->whereHas('CotizacionesProveedores', function ($q) {
                $q->where('seleccionado', 1);
            });
    }

    /*
     |--------------------------------------------------------------------------
     | SCOPES LOCALES
     |--------------------------------------------------------------------------
     */

    /**
     * Scope para filtrar partidas confirmadas.
     *
     */
    public function scopeConfirmadas($query)
    {
        return $query->where('confirmado', 1);
    }

    /**
     * Scope para filtrar partidas pendientes de ingreso o surtido en almacén (estatus 0).
     *
     */
    public function scopePendientes($query)
    {
        return $query->where('estatus_almacen', 0);
    }

    /**
     * Scope para filtrar partidas que ya han sido almacenadas (estatus 1).
     *
     */
    public function scopeAlmacenado($query)
    {
        return $query->where('estatus_almacen', 1);
    }

    /**
     * Scope para filtrar partidas que ya han sido consumidas o utilizadas (estatus 2).
     *
     */
    public function scopeUtlizado($query)
    {
        return $query->where('estatus_almacen', 2);
    }
}
