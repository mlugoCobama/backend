<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CatProveedorGas extends Model
{
    protected $table = 'cat_proveedores_gas';
    public $timestamps = false;
    protected $connection = 'ubos';

    protected $fillable = [
        'id', 'giro_id', 'clave', 'nombre', 'tipo_compra',
        'cuenta_pasivo_contable', 'rubro_ubo_id', 'orden_visual', 'activo',
    ];

    protected $casts = [
        'activo' => 'boolean',
    ];

    public function rubroUbo(): BelongsTo
    {
        return $this->belongsTo(CatRubroUbo::class, 'rubro_ubo_id');
    }
}
