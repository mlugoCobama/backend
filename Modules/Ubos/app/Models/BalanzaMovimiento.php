<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;

class BalanzaMovimiento extends Model
{
    protected $table = 'balanza_movimientos';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'periodo_id', 'cuenta_contable', 'descripcion',
        'saldo_inicial', 'cargos', 'abonos', 'saldo_final',
    ];

    protected $casts = [
        'saldo_inicial' => 'float',
        'cargos' => 'float',
        'abonos' => 'float',
        'saldo_final' => 'float',
    ];
}
