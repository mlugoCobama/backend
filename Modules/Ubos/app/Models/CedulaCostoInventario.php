<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;

class CedulaCostoInventario extends Model
{
    protected $table = 'cedula_costo_inventario';
    protected $primaryKey = 'periodo_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'periodo_id',
        'inv_inicial_pesos', 'inv_inicial_vol',
        'compras_pesos', 'compras_vol',
        'estrategias_t_pesos', 'estrategias_t_vol',
        'bonificacion_invalle_pesos', 'bonificacion_invalle_vol',
        'descuentos_compra_pesos',
        'autoconsumo_pesos', 'autoconsumo_vol',
        'inv_final_pesos', 'inv_final_vol',
        'costo_contable_802',
    ];

    protected $casts = [
        'inv_inicial_pesos' => 'float',
        'inv_inicial_vol' => 'float',
        'compras_pesos' => 'float',
        'compras_vol' => 'float',
        'estrategias_t_pesos' => 'float',
        'estrategias_t_vol' => 'float',
        'bonificacion_invalle_pesos' => 'float',
        'bonificacion_invalle_vol' => 'float',
        'descuentos_compra_pesos' => 'float',
        'autoconsumo_pesos' => 'float',
        'autoconsumo_vol' => 'float',
        'inv_final_pesos' => 'float',
        'inv_final_vol' => 'float',
        'costo_contable_802' => 'float',
    ];
}
