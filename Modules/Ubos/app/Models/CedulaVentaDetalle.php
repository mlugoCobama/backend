<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CedulaVentaDetalle extends Model
{
    protected $table = 'cedula_ventas_detalle';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'periodo_id', 'rubro_ubo_id', 'es_efe', 'importe_pesos', 'volumen_kg_lt',
    ];

    protected $casts = [
        'es_efe' => 'boolean',
        'importe_pesos' => 'float',
        'volumen_kg_lt' => 'float',
        'unitario_pesos' => 'float',
    ];

    public function rubro(): BelongsTo
    {
        return $this->belongsTo(CatRubroUbo::class, 'rubro_ubo_id');
    }
}
