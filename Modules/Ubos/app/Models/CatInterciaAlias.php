<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatInterciaAlias extends UbosModel
{
    protected $connection = 'ubos';
    protected $table = 'cat_intercias_alias';

    protected $fillable = [
        'intercia_empresa_id',
        'nombre_alias',
        'nombre_normalizado',
        'solo_prefijo_cuenta',
        'activo',
    ];

    protected $casts = [
        'intercia_empresa_id' => 'integer',
        'activo'              => 'boolean',
    ];

    public function interciaEmpresa(): BelongsTo
    {
        return $this->belongsTo(CatInterciaEmpresa::class, 'intercia_empresa_id');
    }
}
