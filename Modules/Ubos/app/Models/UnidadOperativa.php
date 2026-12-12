<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class UnidadOperativa extends Model
{

    use HasFactory;

    protected $table = 'unidades_operativas';

    protected $fillable = [
        'empresa_id', 'giro_id', 'codigo', 'nombre',
        'unidad_medida', 'prefijo_centro_costos', 'orden_consolidado', 'consolidado', 'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'orden_consolidado' => 'integer',
    ];

    protected $connection = 'ubos';

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function giro(): BelongsTo
    {
        return $this->belongsTo(CatGiroNegocio::class, 'giro_id');
    }

    public function periodos(): HasMany
    {
        return $this->hasMany(PeriodoMensual::class, 'unidad_operativa_id');
    }
}
