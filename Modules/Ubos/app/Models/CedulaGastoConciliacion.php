<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CedulaGastoConciliacion extends Model
{
    protected $table = 'cedula_gastos_conciliacion';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'periodo_id', 'concepto_id', 'importe_contable',
        'ajuste_gastos', 'conciliable_ubo', 'planeacion_contra', 'importe_rt',
    ];

    protected $casts = [
        'importe_contable' => 'float',
        'ajuste_gastos' => 'float',
        'conciliable_ubo' => 'float',
        'planeacion_contra' => 'float',
        'importe_rt' => 'float',
        'total_ubo' => 'float',
    ];

    public function concepto(): BelongsTo
    {
        return $this->belongsTo(CatConceptoCedula::class, 'concepto_id');
    }
}
