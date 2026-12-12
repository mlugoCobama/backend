<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UboSnapshotMensual extends Model
{
    protected $table = 'ubo_snapshot_mensual';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'giro_id', 'anio', 'mes', 'unidad_operativa_id', 'rubro_id', 'periodo_id',
        'mes_pesos', 'mes_volumen', 'mes_uni',
        'acum_pesos', 'acum_volumen', 'acum_uni',
    ];

    protected $casts = [
        'mes_pesos' => 'float',
        'mes_volumen' => 'float',
        'mes_uni' => 'float',
        'acum_pesos' => 'float',
        'acum_volumen' => 'float',
        'acum_uni' => 'float',
    ];

    public function rubro(): BelongsTo
    {
        return $this->belongsTo(CatRubroUbo::class, 'rubro_id');
    }
}
