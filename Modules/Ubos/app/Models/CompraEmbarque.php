<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompraEmbarque extends Model
{
    protected $table = 'compras_embarques';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'periodo_id', 'proveedor_id', 'seccion', 'descripcion',
        'folio_embarque', 'precio_unitario', 'flete', 'margen',
        'sobre_precio', 'volumen_kg_lt', 'importe_pesos', 'embarque_origen_id',
    ];

    protected $casts = [
        'precio_unitario' => 'float',
        'flete' => 'float',
        'margen' => 'float',
        'sobre_precio' => 'float',
        'total_pv' => 'float',
        'volumen_kg_lt' => 'float',
        'importe_pesos' => 'float',
    ];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(CatProveedorGas::class, 'proveedor_id');
    }
}
