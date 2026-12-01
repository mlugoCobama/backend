<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\DocumentosFacturaFactory;

/**
 * Modelo para el resguardo de representaciones impresas (PDF) y archivos XML de facturas fiscales de compra.
 *
 */
class DocumentosFactura extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'tipo_documento',
        'xml',
        'representacion_impresa',
        'fecha',
        'com_documentos_ordenes_compra_id'
    ];

    /**
     * Nombre de la tabla
     */
    protected $table = 'com_docs_factura';

    /**
     * Documento de orden de compra asociado.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function DocumentoOrdenCompra() {
       return $this->belongsTo(DocumentosOrdenesCompra::class);
    }
}
