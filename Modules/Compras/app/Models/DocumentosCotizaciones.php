<?php

namespace Modules\Compras\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Modules\Compras\Database\Factories\DocumentosCotizacionesFactory;

/**
 * Modelo para archivos y comprobantes adjuntos a las cotizaciones.
 *
 */
class DocumentosCotizaciones extends Model
{
    use HasFactory;
    use Auditable;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [
        'ruta'
    ];
    /**
     * Nombre de la tabla
     */
    protected $table = 'com_DocumentosCotizaciones';
    /*
     |--------------------------------------------------------------------------
     | RELACIONES DE BASE DE DATOS
     |--------------------------------------------------------------------------
     */
     /**
      * Cotización a la que pertenece el documento.
      *
      * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
      */
    public function Cotizacion() {
        return $this->belongsTo(Cotizaciones::class);
    }

}
