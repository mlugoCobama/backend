<?php

namespace Modules\Ubos\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PeriodoMensual extends Model
{
    protected $connection = 'ubos';
    protected $table = 'periodos_mensuales';

    protected $fillable = [
        'unidad_operativa_id', 'giro_id', 'anio', 'mes',
        'dias_habiles', 'precio_publico_c_iva',
        'venta_informe_diario_vol', 'total_efe_reporte_pesos',
        'total_efe_reporte_validacion', 'ingreso_pago_coms_rt', 'ventas_intercias_plan_favor',
        'eficiencia_informe_diario_vol', 'gastos_prorrateados_base',
        'total_gastos_rt_efe', 'total_ingresos_rt_efe',
        'saldo_bancos_edo_cta', 'estatus', 'calculado_at',
    ];

    protected $casts = [
        'anio' => 'integer',
        'mes' => 'integer',
        'dias_habiles' => 'float',
        'precio_publico_c_iva' => 'float',
        'precio_publico_s_iva' => 'float',
        'venta_informe_diario_vol' => 'float',
        'total_efe_reporte_pesos' => 'float',
        'total_efe_reporte_validacion' => 'float',
        'ingreso_pago_coms_rt' => 'float',
        'ventas_intercias_plan_favor' => 'float',
        'eficiencia_informe_diario_vol' => 'float',
        'gastos_prorrateados_base' => 'float',
        'total_gastos_rt_efe' => 'float',
        'total_ingresos_rt_efe' => 'float',
        'saldo_bancos_edo_cta' => 'float',
        'calculado_at' => 'datetime',
    ];

    public function unidadOperativa(): BelongsTo
    {
        return $this->belongsTo(UnidadOperativa::class, 'unidad_operativa_id');
    }

    public function balanzaMovimientos(): HasMany
    {
        return $this->hasMany(BalanzaMovimiento::class, 'periodo_id');
    }

    public function comprasEmbarques(): HasMany
    {
        return $this->hasMany(CompraEmbarque::class, 'periodo_id');
    }

    public function ventasDetalle(): HasMany
    {
        return $this->hasMany(CedulaVentaDetalle::class, 'periodo_id');
    }

    public function costoInventario(): HasOne
    {
        return $this->hasOne(CedulaCostoInventario::class, 'periodo_id');
    }

    public function gastosConciliacion(): HasMany
    {
        return $this->hasMany(CedulaGastoConciliacion::class, 'periodo_id');
    }

    public function otrosRubros(): HasMany
    {
        return $this->hasMany(CedulaOtroRubro::class, 'periodo_id');
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(UboSnapshotMensual::class, 'periodo_id');
    }
}
