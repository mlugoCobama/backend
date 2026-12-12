<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatRubroUbo extends Model
{
    protected $table = 'cat_rubros_ubo';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'id', 'giro_id', 'codigo_bd_excel', 'clave', 'nombre',
        'seccion', 'tipo_renglon', 'signo', 'maneja_volumen',
        'denominador_uni', 'modo_acumulado', 'orden_visual',
    ];

    protected $casts = [
        'maneja_volumen' => 'boolean',
        'orden_visual' => 'integer',
    ];

    public function giro(): BelongsTo
    {
        return $this->belongsTo(CatGiroNegocio::class, 'giro_id');
    }
}
