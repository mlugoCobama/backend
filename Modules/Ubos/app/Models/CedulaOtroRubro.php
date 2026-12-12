<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CedulaOtroRubro extends Model
{
    protected $table = 'cedula_otros_rubros';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'periodo_id', 'concepto_id', 'importe_contable',
        'ajuste_otros', 'planeacion_favor', 'importe_neto',
    ];

    protected $casts = [
        'importe_contable' => 'float',
        'ajuste_otros' => 'float',
        'planeacion_favor' => 'float',
        'importe_neto' => 'float',
    ];

    public function concepto(): BelongsTo
    {
        return $this->belongsTo(CatConceptoCedula::class, 'concepto_id');
    }
}
