<?php

namespace Modules\Ubos\Models;

class CatInterciaTipoCuenta extends UbosModel
{
    protected $connection = 'ubos';
    protected $table = 'cat_intercias_tipos_cuenta';

    protected $fillable = [
        'prefijo_cuenta',
        'tipo_cuenta',
        'naturaleza_intercia',
        'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];
}
