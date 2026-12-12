<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatConceptoCedula extends Model
{
    protected $table = 'cat_conceptos_cedula';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'id', 'giro_id', 'cedula', 'codigo_cuenta', 'nombre',
        'rubro_ubo_id', 'naturaleza_contable', 'concepto_espejo_id', 'orden_visual',
    ];

    public function rubroUbo(): BelongsTo
    {
        return $this->belongsTo(CatRubroUbo::class, 'rubro_ubo_id');
    }
}
