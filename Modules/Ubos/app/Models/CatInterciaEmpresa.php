<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CatInterciaEmpresa extends UbosModel
{
    protected $connection = 'ubos';
    protected $table = 'cat_intercias_empresas';

    protected $fillable = [
        'nombre_canonico',
        'nombre_normalizado',
        'empresa_id',
        'grupo_negocio',
        'activo',
    ];

    protected $casts = [
        'empresa_id' => 'integer',
        'activo'     => 'boolean',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class, 'empresa_id');
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(CatInterciaAlias::class, 'intercia_empresa_id')
            ->orderBy('nombre_alias');
    }
}
