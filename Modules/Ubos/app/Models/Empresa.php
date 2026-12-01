<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Empresa extends Model
{
    protected $table = 'empresas';
    protected $connection = 'ubos';

    protected $fillable = [
        'giro_id', 'codigo', 'razon_social', 'rfc', 'consolidado', 'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function giro(): BelongsTo
    {
        return $this->belongsTo(CatGiroNegocio::class, 'giro_id');
    }

    public function unidadesOperativas(): HasMany
    {
        return $this->hasMany(UnidadOperativa::class, 'empresa_id')->orderBy('orden_consolidado');
    }
}
