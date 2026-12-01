<?php

namespace Modules\Compras\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
// use Modules\Compras\Database\Factories\ObservacionCotizacionFactory;

class ObservacionCotizacion extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     */
    protected $fillable = [ 'cotizacion_id', 'user_id', 'motivo', 'tipo_movimiento', 'fecha'];

    protected $table = 'com_observaciones_cotizacion';

    // protected static function newFactory(): ObservacionCotizacionFactory
    // {
    //     // return ObservacionCotizacionFactory::new();
    // }

    public function cotizacion(){
        return $this->belongsTo(Cotizaciones::class, 'cotizacion_id', 'id');
    }





}
