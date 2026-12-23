<?php

namespace Modules\Compras\Models;

use App\Enums\Pagos\EstatusCorte;
use App\Enums\Pagos\EstatusCorteDetalle;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
// use Modules\Compras\Database\Factories\PagCorteFactory;

class PagCorte extends Model
{
    use HasFactory;
protected $table = 'pag_cortes';

    protected $fillable = [
        'folio_corte',
        'empresa',
        'fecha_elaboracion',
        'fecha_programada_pago',
        'institucion_financiera_pago',
        'cuenta_contable_pago',
        'monto_total',
        'estatus',
        'observaciones_tesoreria',
        'solicita_id',
        'aplico_id',
        'reviso_id',
        'autorizo_id',
        'dir_administrativa_id',
        'contraloria_id'
    ];

    protected function casts(): array
    {
        return [
            'fecha_elaboracion'     => 'date',
            'fecha_programada_pago' => 'date',
            'monto_total'           => 'decimal:2',
            'estatus'               => EstatusCorte::class,
        ];
    }

    public function detalles()
    {
        return $this->hasMany(PagCorteDetalle::class, 'corte_id');
    }

    public function detallesActivos()
    {
        return $this->hasMany(PagCorteDetalle::class, 'corte_id')
            ->whereIn('estatus_linea', [
                EstatusCorteDetalle::INCLUIDO->value,
                EstatusCorteDetalle::PAGADO->value,
            ]);
    }

    public function comentarios()
    {
        return $this->hasMany(PagObligacionComentario::class, 'corte_id');
    }

    // Cadena de firmas
    public function solicita()
    {
        return $this->belongsTo(User::class, 'solicita_id');
    }

    public function aplico()
    {
        return $this->belongsTo(User::class, 'aplico_id');
    }

    public function reviso()
    {
        return $this->belongsTo(User::class, 'reviso_id');
    }

    public function autorizo()
    {
        return $this->belongsTo(User::class, 'autorizo_id');
    }

    /**
     * Recalcula y persiste el monto_total del corte con base en las líneas activas.
     */
    public function recalcularTotal(): void
    {
        $total = $this->detallesActivos()->sum('monto_a_pagar');
        $this->update(['monto_total' => $total]);
    }

    // protected static function newFactory(): PagCorteFactory
    // {
    //     // return PagCorteFactory::new();
    // }
}
