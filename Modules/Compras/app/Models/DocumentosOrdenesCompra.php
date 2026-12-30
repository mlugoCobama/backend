<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\DocumentosOrdenesCompraFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Class DocumentosOrdenesCompra
 *
 * Modelo para la gestión de archivos y comprobantes fiscales vinculados a una Orden de Compra:
 * Facturas electrónicas (XML y PDF), Complementos de Recepción de Pagos (REP XML/PDF)
 * y comprobantes de dispersión/transferencia bancaria.
 *
 */
class DocumentosOrdenesCompra extends Model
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
        'ruta_xml_factura',
        'ruta_pdf_factura',
        'complemento_pago_xml',
        'complemento_pago_pdf',
        'comprobante_pago',
        'orden_compra_id',
        'sync',
        'syncned_at',
        'serie',
        'folio',
        'subtotal',
        'emisor_rfc',
        'total',
        'uuid',
        'fecha_factura'
    ];

    /**
     * Nombre de la tabla en base de datos.
     *
     * @var string
     */
    protected $table = 'com_documentos_ordenes_compra';

    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */

    /**
     * Orden de compra a la que pertenecen los documentos fiscales y comprobantes.
     *
     */
    public function OrdenesCompra(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id', 'id');
    }

    /**
     * Documentos o facturas detalladas asociadas al registro.
     *
     */
    public function documentosFactura(): HasMany
    {
        return $this->hasMany(DocumentosFactura::class, "com_documentos_ordenes_compra_id", "id");
    }
}
