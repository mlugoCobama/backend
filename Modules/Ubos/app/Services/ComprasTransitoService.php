<?php

namespace Modules\Ubos\Services;

use Modules\Ubos\Models\CedulaCostoInventario;
use Modules\Ubos\Models\CompraEmbarque;
use Modules\Ubos\Models\PeriodoMensual;
use Illuminate\Support\Facades\DB;

class ComprasTransitoService
{
    /**
     * Guarda las compras/embarques del mes, actualiza el total de compras en cedula_costo_inventario
     * y si existen embarques en tránsito (COMPRAS_EN_TRANSITO positivos), genera o actualiza
     * automáticamente sus reversos negativos en el mes siguiente.
     */
    public function sincronizarComprasYTransito(PeriodoMensual $periodo): void
    {
        DB::transaction(function () use ($periodo) {
            // 1. Sumar todas las secciones que integran el Rubro 13 (Compras de Gas)
            $totales = CompraEmbarque::where('periodo_id', $periodo->id)
                ->whereIn('seccion', [
                    'COMPRAS_INVALLE_SONI',
                    'COMPRAS_TERCEROS',
                    'OTROS_AJUSTES',
                    'NOTA_CREDITO_TRAGAMEX',
                    'COMPRAS_EN_TRANSITO',
                ])
                ->selectRaw('COALESCE(SUM(volumen_kg_lt), 0) as total_vol, COALESCE(SUM(importe_pesos), 0) as total_pesos')
                ->first();

            // Suma de Plan en Contra en compras (si existiera)
            $notasCredito = CompraEmbarque::where('periodo_id', $periodo->id)
                ->where('seccion', 'NOTAS_CREDITO_COMPRAS')
                ->sum('importe_pesos');

            $costoInv = CedulaCostoInventario::firstOrNew(['periodo_id' => $periodo->id]);
            $costoInv->compras_vol         = (float) $totales->total_vol;
            $costoInv->compras_pesos       = (float) $totales->total_pesos;
            $costoInv->notas_credito_pesos = (float) $notasCredito;
            $costoInv->save();

            // 2. Automatización de Tránsito hacia el mes siguiente
            $this->propagarReversoTransitoMesSiguiente($periodo);
        });

        // 3. Recalcular Snapshot UBO
        app(UboCalculatorService::class)->recalcularDesdeMes(
            $periodo->unidad_operativa_id,
            $periodo->anio,
            $periodo->mes
        );
    }

    private function propagarReversoTransitoMesSiguiente(PeriodoMensual $periodoActual): void
    {
        $anioSig = $periodoActual->mes === 12 ? $periodoActual->anio + 1 : $periodoActual->anio;
        $mesSig  = $periodoActual->mes === 12 ? 1 : $periodoActual->mes + 1;

        $periodoSiguiente = PeriodoMensual::where('unidad_operativa_id', $periodoActual->unidad_operativa_id)
            ->where('anio', $anioSig)
            ->where('mes', $mesSig)
            ->first();

        if (!$periodoSiguiente) {
            return;
        }

        // Embarques que quedaron en tránsito al cierre de este mes (positivos y sin embarque_origen_id)
        $embarquesTransitoActuales = CompraEmbarque::where('periodo_id', $periodoActual->id)
            ->where('seccion', 'COMPRAS_EN_TRANSITO')
            ->whereNull('embarque_origen_id')
            ->where('volumen_kg_lt', '>', 0)
            ->get();

        // Eliminar reversos automáticos previos en el mes siguiente que provengan de este periodo
        CompraEmbarque::where('periodo_id', $periodoSiguiente->id)
            ->where('seccion', 'COMPRAS_EN_TRANSITO')
            ->whereNotNull('embarque_origen_id')
            ->delete();

        // Insertar los nuevos reversos negativos en el mes siguiente
        foreach ($embarquesTransitoActuales as $emb) {
            CompraEmbarque::create([
                'periodo_id'         => $periodoSiguiente->id,
                'proveedor_id'       => $emb->proveedor_id,
                'seccion'            => 'COMPRAS_EN_TRANSITO',
                'descripcion'        => $emb->descripcion,
                'folio_embarque'     => $emb->folio_embarque,
                'precio_unitario'    => $emb->precio_unitario,
                'flete'              => $emb->flete,
                'margen'             => $emb->margen,
                'sobre_precio'       => $emb->sobre_precio,
                'volumen_kg_lt'      => -1 * abs($emb->volumen_kg_lt),
                'importe_pesos'      => -1 * abs($emb->importe_pesos),
                'embarque_origen_id' => $emb->id,
            ]);
        }

        // También encadenar el Inventario Final del mes actual como Inventario Inicial del mes siguiente
        $costoActual = CedulaCostoInventario::find($periodoActual->id);
        if ($costoActual && $costoActual->inv_final_vol > 0) {
            $costoSig = CedulaCostoInventario::firstOrNew(['periodo_id' => $periodoSiguiente->id]);
            $costoSig->inv_inicial_pesos = $costoActual->inv_final_pesos;
            $costoSig->inv_inicial_vol   = $costoActual->inv_final_vol;
            $costoSig->save();
        }
    }
}
