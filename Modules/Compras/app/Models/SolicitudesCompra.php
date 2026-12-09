<?php

namespace Modules\Compras\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\SolicitudesCompraFactory;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Class SolicitudesCompra
 *
 * Modelo representativo de una Solicitud o Requisición de Compra en el sistema.
 * Puede ser de tipo Compras Generales (1), Macro Taller (2) o Recursos Tecnológicos / TI (3).
 *
 * @property int $id Identificador único de la solicitud
 * @property string $folio Folio oficial de la solicitud (ej. SC-2026-0001)
 * @property int $usuario_destino ID del usuario receptor o de la unidad destino del bien
 * @property string $motivo Justificación de la requisición o compra
 * @property string $fecha Fecha de creación de la solicitud
 * @property int $c_c Centro de costos asignado al gasto
 * @property int $activo Bandera de estatus activo/inactivo (1=Activo, 0=Inactivo)
 * @property int $usuario_solicita ID del colaborador que solicita la compra
 * @property int $empresa Número de intercompañía o ID de la empresa solicitante
 * @property int $estatus Estatus actual del ciclo de vida (\App\Enums\EstatusSolicitud)
 * @property string|null $observaciones Observaciones o notas adicionales
 * @property int|null $com_cat_sistemas_auto_id ID del sistema vehicular o categoría asociada
 * @property int|null $com_cat_tipos_mantenimiento_id ID del tipo de mantenimiento asociado
 * @property string|null $folio_requisicion Folio secundario o de requisición física
 * @property string|null $razon_cancelacion Justificación en caso de que la solicitud haya sido cancelada
 * @property int $tipo Tipo de compra (1=General, 2=Macro taller, 3=TI, 4=Autos)
 * @property bool|int $requiere_anticipo Indica si la solicitud requiere desembolso de anticipo
 * @property string|null $motivo_revision Razón por la cual la solicitud fue devuelta a revisión
 * @property string|null $auto_admin Firma o bandera de autorización administrativa
 * @property string|null $auto_gg Firma o bandera de autorización por Gerencia General
 * @property string|null $auto_macro Firma o bandera de autorización por Taller Macro
 *
 */
class SolicitudesCompra extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * Atributos asignables de forma masiva.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'folio',
        'usuario_destino',
        'motivo',
        'fecha',
        'c_c',
        'activo',
        'usuario_solicita',
        'empresa',
        'estatus',
        'observaciones',
        'com_cat_sistemas_auto_id',
        'com_cat_tipos_mantenimiento_id',
        'folio_requisicion',
        'razon_cancelacion',
        'tipo',
        'requiere_anticipo',
        'motivo_revision',
        'auto_admin',
        'auto_gg',
        'auto_macro'
    ];

    /**
     * Nombre de la tabla en base de datos.
     *
     * @var string
     */
    protected $table = 'com_solicitudes_compra';

    /**
     * Scope para filtrar únicamente registros activos.
     *
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('activo', 1);
    }

    /**
     * Scope para filtrar solicitudes de compras generales comunes (tipo 1).
     *
     */
    public function scopeCompras(Builder $query): Builder
    {
        return $query->where('tipo', 1);
    }

    /**
     * Scope para filtrar solicitudes originadas en Macro Taller (tipo 2).
     *
     */
    public function scopeMacrotaller(Builder $query): Builder
    {
        return $query->where('tipo', 2);
    }

    /**
     * Scope para filtrar solicitudes de Recursos Tecnológicos / TI (tipo 3).
     *
     */
    public function scopeRtecnologicos(Builder $query): Builder
    {
        return $query->where('tipo', 3);
    }

    /**
     * Scope para filtrar solicitudes que han superado la etapa inicial de autorización (estatus > 1).
     *
     */
    public function scopeAutorizadas(Builder $query): Builder
    {
        return $query->where('estatus', '>', 1);
    }

    /**
     * Scope para vistas administrativas globales (tipos 1, 3 y 4).
     *
     */
    public function scopeAdministrador(Builder $query): Builder
    {
        return $query->whereIn('tipo', [1, 3, 4]);
    }

    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */

    /**
     * Obtiene el listado completo de artículos o partidas que integran la solicitud.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function DetallesSolicitud(): HasMany
    {
        return $this->hasMany(DetalleSolicitud::class, 'solicitudes_compra_id');
    }

    /**
     * Obtiene las partidas que ya han sido confirmadas para cotización o compra.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function detallesConfirmados(): HasMany
    {
        return $this->hasMany(DetalleSolicitud::class, 'solicitudes_compra_id')->where('confirmado', 1);
    }

    /**
     * Obtiene las cotizaciones solicitadas a proveedores para esta requisición.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function Cotizaciones(): HasOne
    {
        return $this->hasOne(Cotizaciones::class, 'solicitudes_compra_id', 'id');
    }

    /**
     * Obtiene la orden de trabajo vinculada a la solicitud (en solicitudes de Macro Taller).
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function OrdenTrabajo(): HasOne
    {
        return $this->hasOne(OrdenTrabajo::class, 'com_solicitudes_compra_id', 'id');
    }

    /**
     * Obtiene los datos del vehículo destino cuando la compra es una refacción vehicular.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function DestinoVehiculo(): BelongsTo
    {
        return $this->belongsTo(DatosVehiculo::class, 'usuario_destino', 'id');
    }

    /**
     * Obtiene la categoría del tipo de mantenimiento (preventivo, correctivo, etc.).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function TipoMantenimiento(): BelongsTo
    {
        return $this->belongsTo(CatTiposMantenimiento::class, 'com_cat_tipos_mantenimiento_id', 'id');
    }

    /**
     * Obtiene el sistema automotriz al que aplica la refacción solicitada.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function SistemaMantenimiento(): BelongsTo
    {
        return $this->belongsTo(CatSistemasAuto::class, 'com_cat_sistemas_auto_id', 'id');
    }
}
