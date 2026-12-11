<?php

namespace Modules\Compras\Models;

use App\Enums\Pagos\EstatusObligacion;
use App\Enums\Pagos\FrecuenciaPago;
use App\Enums\Pagos\OrigenModulo;
use App\Enums\Pagos\PrioridadPago;
use App\Enums\Pagos\TipoInstrumentoPago;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use App\Enums\Pagos\EstatusComprobante;

// use Modules\Compras\Database\Factories\PagObligacionFactory;

class PagObligacion extends Model
{
    use HasFactory;

    protected $table = 'pag_obligaciones';

    protected $fillable = [
        'empresa',
        'origen_modulo',
        'origen_id',
        'origen_folio',
        'descripcion',
        'cuenta_contable',
        'tipo_folio_comprobante',
        'metodo_pago',
        'frecuencia_pago',
        'prioridad',
        'tipo_instrumento',
        'proveedor_id',
        'rfc_beneficiario',
        'beneficiario',
        'banco',
        'cuenta_clabe',
        'convenio',
        'linea_captura',
        'archivo_pago_url',
        'archivo_xml_url',
        'monto_total',
        'saldo_pendiente',
        'permite_pago_parcial',
        'es_recuperable',
        'fecha_vencimiento',
        'estatus_comprobante',
        'estatus',
    ];

    protected function casts(): array
    {
        return [
            'origen_modulo'        => OrigenModulo::class,
            'frecuencia_pago'      => FrecuenciaPago::class,
            'prioridad'            => PrioridadPago::class,
            'tipo_instrumento'     => TipoInstrumentoPago::class,
            'estatus'              => EstatusObligacion::class,
            'estatus_comprobante'  => EstatusComprobante::class,
            'monto_total'          => 'decimal:2',
            'saldo_pendiente'      => 'decimal:2',
            'permite_pago_parcial' => 'boolean',
            'es_recuperable'       => 'boolean',
            'fecha_vencimiento'    => 'date',
        ];
    }

    public function detallesCorte()
    {
        return $this->hasMany(PagCorteDetalle::class, 'obligacion_id');
    }

    public function comentarios()
    {
        return $this->hasMany(PagObligacionComentario::class, 'obligacion_id')
            ->latest();
    }

    public function proveedor(){
        return $this->belongsTo(Proveedores::class, 'proveedor_id','id' );
    }

    /**
     * Obligaciones listas para seleccionarse en un nuevo corte de pago.
     */
    public function scopeDisponiblesParaCorte(Builder $query, ?string $empresa = null)
    {
        return $query
            ->whereIn('estatus', [
                EstatusObligacion::PENDIENTE->value,
                EstatusObligacion::EN_ESPERA->value,
                EstatusObligacion::PAGADO_PARCIAL->value,
            ])
            ->where('saldo_pendiente', '>', 0)
            ->when($empresa, fn (Builder $q) => $q->where('empresa', trim($empresa)));
    }

    public function ultimoComentario()
    {
        return $this->hasOne(PagObligacionComentario::class, 'obligacion_id')
            ->latestOfMany();
    }
}
