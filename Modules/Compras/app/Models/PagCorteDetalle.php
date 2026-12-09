<?php

namespace Modules\Compras\Models;

use App\Enums\Pagos\EstatusCorteDetalle;
use App\Enums\Pagos\PrioridadPago;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;

// use Modules\Compras\Database\Factories\PagCorteDetalleFactory;

class PagCorteDetalle extends Model
{
    use HasFactory;

protected $table = 'pag_corte_detalle';

    protected $fillable = [
        'corte_id',
        'obligacion_id',
        'monto_a_pagar',
        'prioridad_corte',
        'observaciones_pago',
        'estatus_linea',
        'referencia_bancaria',
        'fecha_pago_real',
    ];

    protected function casts(): array
    {
        return [
            'monto_a_pagar'   => 'decimal:2',
            'prioridad_corte' => PrioridadPago::class,
            'estatus_linea'   => EstatusCorteDetalle::class,
            'fecha_pago_real' => 'datetime',
        ];
    }

    public function corte()
    {
        return $this->belongsTo(PagCorte::class, 'corte_id');
    }

    public function obligacion()
    {
        return $this->belongsTo(PagObligacion::class, 'obligacion_id');
    }

    public function scopeIncluidos(Builder $query)
    {
        return $query->where('estatus_linea', EstatusCorteDetalle::INCLUIDO->value);
    }

    // protected static function newFactory(): PagCorteDetalleFactory
    // {
    //     // return PagCorteDetalleFactory::new();
    // }
}
