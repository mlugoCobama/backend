<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Ubos\Models\CedulaCostoInventario;
use Modules\Ubos\Models\CedulaVentaDetalle;
use Modules\Ubos\Models\CompraEmbarque;
use Modules\Ubos\Models\PeriodoMensual;
use Modules\Ubos\Models\CatProveedorGas;
use Modules\Ubos\Models\BalanzaMovimiento;

use Modules\Ubos\Services\ComprasTransitoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CedulaCostoController extends Controller
{
     /**
     * GET /api/ubo/periodos/cedula-costo?unidad_operativa_id=1&anio=2026&mes=1
     * Obtiene la Cédula para la Determinación del Costo de Ventas (hoja c-costos).
     */
    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'unidad_operativa_id' => 'required|integer|exists:ubos.unidades_operativas,id',
            'anio'                => 'required|integer|min:2020|max:2050',
            'mes'                 => 'required|integer|min:1|max:12',
        ]);

        $periodo = PeriodoMensual::firstOrCreate(
            [
                'unidad_operativa_id' => $validated['unidad_operativa_id'],
                'anio'                => $validated['anio'],
                'mes'                 => $validated['mes'],
            ],
            [
                'giro_id'              => 1,
                'dias_habiles'         => 26,
                'precio_publico_c_iva' => 0,
                'estatus'              => 'ABIERTO',
            ]
        );

        $this->inicializarCostoInventarioSiNoExiste($periodo);

        $periodo->load(['unidadOperativa.empresa', 'costoInventario', 'comprasEmbarques.proveedor']);

        return response()->json($this->construirPayload($periodo));
    }

    /**
     * PUT /api/ubo/periodos/{periodo}/cedula-costo
     * Guarda la Cédula de Costo de Ventas (Embarques, Tránsito, Notas de Crédito, Inventarios y Eficiencia).
     */
    public function update(Request $request, PeriodoMensual $periodo, ComprasTransitoService $comprasService): JsonResponse
    {
        $data = $request->validate([
            'inv_inicial_vol'               => 'required|numeric',
            'inv_inicial_pesos'             => 'nullable|numeric',
            'descuentos_compra_pesos'       => 'nullable|numeric',
            'autoconsumo_vol'               => 'required|numeric',
            'autoconsumo_pesos'             => 'nullable|numeric',
            'inv_final_vol'                 => 'required|numeric',
            'inv_final_pesos'               => 'nullable|numeric',
            'costo_contable_802'            => 'nullable|numeric',
            'eficiencia_informe_diario_vol' => 'required|numeric',
            'embarques'                     => 'present|array',
            'embarques.*.proveedor_id'      => 'nullable|integer|exists:ubos.cat_proveedores_gas,id',
            'embarques.*.seccion'           => 'required|string|in:COMPRAS_INVALLE_SONI,COMPRAS_TERCEROS,OTROS_AJUSTES,NOTA_CREDITO_TRAGAMEX,COMPRAS_EN_TRANSITO,PLAN_EN_CONTRA,NOTAS_CREDITO_COMPRAS',
            'embarques.*.descripcion'       => 'required|string|max:150',
            'embarques.*.folio_embarque'    => 'nullable|string|max:40',
            'embarques.*.precio_unitario'   => 'nullable|numeric',
            'embarques.*.flete'             => 'nullable|numeric',
            'embarques.*.margen'            => 'nullable|numeric',
            'embarques.*.sobre_precio'      => 'nullable|numeric',
            'embarques.*.volumen_kg_lt'     => 'nullable|numeric',
            'embarques.*.importe_pesos'     => 'required|numeric',
        ]);

        DB::connection('ubos')->transaction(function () use ($periodo, $data) {
            $periodo->update([
                'eficiencia_informe_diario_vol' => (float) $data['eficiencia_informe_diario_vol'],
            ]);

            $costoInv = CedulaCostoInventario::firstOrNew(['periodo_id' => $periodo->id]);
            $costoInv->inv_inicial_vol = (float) $data['inv_inicial_vol'];
            if (array_key_exists('inv_inicial_pesos', $data) && $data['inv_inicial_pesos'] !== null) {
                $costoInv->inv_inicial_pesos = (float) $data['inv_inicial_pesos'];
            }
            if (array_key_exists('descuentos_compra_pesos', $data) && $data['descuentos_compra_pesos'] !== null) {
                $costoInv->descuentos_compra_pesos = (float) $data['descuentos_compra_pesos'];
            }
            $costoInv->autoconsumo_vol = (float) $data['autoconsumo_vol'];
            if (array_key_exists('autoconsumo_pesos', $data) && $data['autoconsumo_pesos'] !== null) {
                $costoInv->autoconsumo_pesos = (float) $data['autoconsumo_pesos'];
            }
            $costoInv->inv_final_vol = (float) $data['inv_final_vol'];
            if (array_key_exists('inv_final_pesos', $data) && $data['inv_final_pesos'] !== null) {
                $costoInv->inv_final_pesos = (float) $data['inv_final_pesos'];
            }
            if (array_key_exists('costo_contable_802', $data) && $data['costo_contable_802'] !== null) {
                $costoInv->costo_contable_802 = (float) $data['costo_contable_802'];
            }
            $costoInv->save();

            // Reemplazar embarques manuales del mes (conservando los reversos automáticos que vienen del mes anterior)
            CompraEmbarque::where('periodo_id', $periodo->id)
                ->whereNull('embarque_origen_id')
                ->delete();

            foreach ($data['embarques'] as $emb) {
                $descripcion = trim((string) ($emb['descripcion'] ?? ''));
                if ($descripcion === '') {
                    continue;
                }

                CompraEmbarque::create([
                    'periodo_id'      => $periodo->id,
                    'proveedor_id'    => $emb['proveedor_id'] ?? null,
                    'seccion'         => $emb['seccion'],
                    'descripcion'     => $descripcion,
                    'folio_embarque'  => $emb['folio_embarque'] ?? null,
                    'precio_unitario' => (float) ($emb['precio_unitario'] ?? 0),
                    'flete'           => (float) ($emb['flete'] ?? 0),
                    'margen'          => (float) ($emb['margen'] ?? 0),
                    'sobre_precio'    => (float) ($emb['sobre_precio'] ?? 0),
                    'volumen_kg_lt'   => (float) ($emb['volumen_kg_lt'] ?? 0),
                    'importe_pesos'   => (float) ($emb['importe_pesos'] ?? 0),
                ]);
            }
        });

        // Suma embarques, propaga reversos de tránsito al mes siguiente y recalcula UBO
        $comprasService->sincronizarComprasYTransito($periodo);

        $periodoFresco = $periodo->fresh(['unidadOperativa.empresa', 'costoInventario', 'comprasEmbarques.proveedor']);

        return response()->json([
            'message'      => 'Cédula de Costos guardada. Embarques, tránsito y cascada UBO actualizados correctamente.',
            'cedula_costo' => $this->construirPayload($periodoFresco),
        ]);
    }

    /**
     * Inicializa el registro en `cedula_costo_inventario` sincronizando saldos desde Balanza
     * o encadenando el inventario final del mes inmediato anterior si aún no existe.
     */
    private function inicializarCostoInventarioSiNoExiste(PeriodoMensual $periodo): void
    {
        $costo = CedulaCostoInventario::find($periodo->id);
        if ($costo) {
            return;
        }

        $costo = new CedulaCostoInventario(['periodo_id' => $periodo->id]);

        // 1. Intentar leer cuentas contables de balanza_movimientos si ya fue importada
        $saldosBalanza = BalanzaMovimiento::where('periodo_id', $periodo->id)
            ->whereIn('cuenta_contable', ['114', '0114', '706', '0706', '802', '0802', '0802-0001', '0806-0003-0001-0001'])
            ->get()
            ->keyBy('cuenta_contable');

        $cta114 = $saldosBalanza->get('114') ?? $saldosBalanza->get('0114');
        if ($cta114) {
            $costo->inv_inicial_pesos = (float) $cta114->saldo_inicial;
            $costo->inv_final_pesos   = (float) $cta114->saldo_final;
        }
        $cta706 = $saldosBalanza->get('706') ?? $saldosBalanza->get('0706');
        if ($cta706) {
            $costo->descuentos_compra_pesos = (float) $cta706->abonos - (float) $cta706->cargos;
        }
        $cta802 = $saldosBalanza->get('802') ?? $saldosBalanza->get('0802') ?? $saldosBalanza->get('0802-0001');
        if ($cta802) {
            $costo->costo_contable_802 = (float) $cta802->cargos - (float) $cta802->abonos;
        }
        if ($saldosBalanza->has('0806-0003-0001-0001')) {
            $ctaAuto = $saldosBalanza->get('0806-0003-0001-0001');
            $costo->autoconsumo_pesos = (float) $ctaAuto->cargos - (float) $ctaAuto->abonos;
        }

        // 2. Encadenar Inventario Final del mes anterior como Inventario Inicial si sigue en 0
        $anioAnt = $periodo->mes === 1 ? $periodo->anio - 1 : $periodo->anio;
        $mesAnt  = $periodo->mes === 1 ? 12 : $periodo->mes - 1;
        $periodoAnterior = PeriodoMensual::where('unidad_operativa_id', $periodo->unidad_operativa_id)
            ->where('anio', $anioAnt)
            ->where('mes', $mesAnt)
            ->first();

        if ($periodoAnterior) {
            $costoAnt = CedulaCostoInventario::find($periodoAnterior->id);
            if ($costoAnt) {
                if ($costo->inv_inicial_pesos == 0 && $costoAnt->inv_final_pesos > 0) {
                    $costo->inv_inicial_pesos = (float) $costoAnt->inv_final_pesos;
                }
                if ($costo->inv_inicial_vol == 0 && $costoAnt->inv_final_vol > 0) {
                    $costo->inv_inicial_vol = (float) $costoAnt->inv_final_vol;
                }
            }
        }

        $costo->save();
    }

    /**
     * Construye la respuesta estructurada de la Cédula de Costo de Ventas (hoja c-costos).
     */
    public function construirPayload(PeriodoMensual $periodo): array
    {
        $costo = $periodo->costoInventario ?? new CedulaCostoInventario([
            'periodo_id' => $periodo->id,
        ]);

        // Si existen movimientos en Balanza y algunos campos contables están en 0, hidratar de Balanza
        $saldosBalanza = BalanzaMovimiento::where('periodo_id', $periodo->id)
            ->whereIn('cuenta_contable', ['114', '0114', '706', '0706', '802', '0802', '0802-0001', '0806-0003-0001-0001'])
            ->get()
            ->keyBy('cuenta_contable');

        $invInicialPesos = (float) $costo->inv_inicial_pesos;
        $invFinalPesos   = (float) $costo->inv_final_pesos;
        $desctos706Pesos = (float) $costo->descuentos_compra_pesos;
        $autoconsumoPesos = (float) $costo->autoconsumo_pesos;
        $costo802Pesos   = (float) $costo->costo_contable_802;

        $mov114 = $saldosBalanza->get('114') ?? $saldosBalanza->get('0114');
        if ($invInicialPesos == 0.0 && $mov114) {
            $invInicialPesos = (float) $mov114->saldo_inicial;
        }
        if ($invFinalPesos == 0.0 && $mov114) {
            $invFinalPesos = (float) $mov114->saldo_final;
        }
        $mov706 = $saldosBalanza->get('706') ?? $saldosBalanza->get('0706');
        if ($desctos706Pesos == 0.0 && $mov706) {
            $desctos706Pesos = (float) $mov706->abonos - (float) $mov706->cargos;
        }
        if ($autoconsumoPesos == 0.0 && $saldosBalanza->has('0806-0003-0001-0001')) {
            $movAuto = $saldosBalanza->get('0806-0003-0001-0001');
            $autoconsumoPesos = (float) $movAuto->cargos - (float) $movAuto->abonos;
        }
        if ($costo802Pesos == 0.0) {
            $mov802 = $saldosBalanza->get('802') ?? $saldosBalanza->get('0802') ?? $saldosBalanza->get('0802-0001');
            if ($mov802) {
                $costo802Pesos = (float) $mov802->cargos - (float) $mov802->abonos;
            }
        }

        // Catálogo de proveedores de gas activos para el giro
        $proveedores = CatProveedorGas::where('giro_id', $periodo->giro_id)
            ->where('activo', true)
            ->orderBy('orden_visual')
            ->get();

        // Agrupar embarques por sección
        $embarques = $periodo->comprasEmbarques ?? collect();
        $porSeccion = $embarques->groupBy('seccion');

        $formatearSeccion = function (string $claveSeccion) use ($porSeccion): array {
            $items = ($porSeccion->get($claveSeccion) ?? collect())->map(function (CompraEmbarque $e) {
                return [
                    'id'                    => $e->id,
                    'proveedor_id'          => $e->proveedor_id,
                    'proveedor_nombre'      => $e->proveedor?->nombre,
                    'seccion'               => $e->seccion,
                    'descripcion'           => $e->descripcion,
                    'folio_embarque'        => $e->folio_embarque,
                    'precio_unitario'       => round((float) $e->precio_unitario, 6),
                    'flete'                 => round((float) $e->flete, 6),
                    'margen'                => round((float) $e->margen, 6),
                    'sobre_precio'          => round((float) $e->sobre_precio, 6),
                    'total_pv'              => round((float) $e->total_pv, 6),
                    'volumen_kg_lt'         => round((float) $e->volumen_kg_lt, 4),
                    'importe_pesos'         => round((float) $e->importe_pesos, 4),
                    'embarque_origen_id'    => $e->embarque_origen_id,
                    'es_reverso_automatico' => $e->embarque_origen_id !== null,
                ];
            })->values();

            $sumVol   = round((float) $items->sum('volumen_kg_lt'), 4);
            $sumPesos = round((float) $items->sum('importe_pesos'), 4);

            return [
                'seccion'  => $claveSeccion,
                'renglones'=> $items,
                'subtotal' => [
                    'volumen_kg_lt' => $sumVol,
                    'importe_pesos' => $sumPesos,
                ],
            ];
        };

        $secInvalle       = $formatearSeccion('COMPRAS_INVALLE_SONI');
        $secTerceros      = $formatearSeccion('COMPRAS_TERCEROS');
        $secOtros         = $formatearSeccion('OTROS_AJUSTES');
        $secTragamex      = $formatearSeccion('NOTA_CREDITO_TRAGAMEX');
        $secTransito      = $formatearSeccion('COMPRAS_EN_TRANSITO');
        $secPlanContra    = $formatearSeccion('PLAN_EN_CONTRA');
        $secNotasCredito  = $formatearSeccion('NOTAS_CREDITO_COMPRAS');

        // Total Compras (Suma de las 5 secciones operativas de compra)
        $comprasBrutasVol = round(
            $secInvalle['subtotal']['volumen_kg_lt']
            + $secTerceros['subtotal']['volumen_kg_lt']
            + $secOtros['subtotal']['volumen_kg_lt']
            + $secTragamex['subtotal']['volumen_kg_lt']
            + $secTransito['subtotal']['volumen_kg_lt'],
            4
        );
        $comprasBrutasPesos = round(
            $secInvalle['subtotal']['importe_pesos']
            + $secTerceros['subtotal']['importe_pesos']
            + $secOtros['subtotal']['importe_pesos']
            + $secTragamex['subtotal']['importe_pesos']
            + $secTransito['subtotal']['importe_pesos'],
            4
        );

        // Si en BD ya había un acumulado de compras y aún no hay filas individuales cargadas, respetar el de BD
        if ($embarques->isEmpty() && ($costo->compras_pesos != 0 || $costo->compras_vol != 0)) {
            $comprasBrutasPesos = round((float) $costo->compras_pesos, 4);
            $comprasBrutasVol   = round((float) $costo->compras_vol, 4);
        }

        $notasCreditoPesos = $secNotasCredito['subtotal']['importe_pesos'] != 0
            ? $secNotasCredito['subtotal']['importe_pesos']
            : round((float) $costo->notas_credito_pesos, 4);
        $notasCreditoVol = $secNotasCredito['subtotal']['volumen_kg_lt'] != 0
            ? $secNotasCredito['subtotal']['volumen_kg_lt']
            : round((float) $costo->notas_credito_vol, 4);

        $planContraPesos = $secPlanContra['subtotal']['importe_pesos'] != 0
            ? $secPlanContra['subtotal']['importe_pesos']
            : round((float) $costo->plan_en_contra_pesos, 4);
        $planContraVol = $secPlanContra['subtotal']['volumen_kg_lt'] != 0
            ? $secPlanContra['subtotal']['volumen_kg_lt']
            : round((float) $costo->plan_en_contra_vol, 4);

        // Resumen por Proveedor (Rubros 45..50 de Base de Datos Mensual UBO)
        $resumenProveedores = $proveedores->map(function (CatProveedorGas $prov) use ($embarques) {
            $filasProv = $embarques->where('proveedor_id', $prov->id);
            $vol   = round((float) $filasProv->sum('volumen_kg_lt'), 4);
            $pesos = round((float) $filasProv->sum('importe_pesos'), 4);
            return [
                'proveedor_id'   => $prov->id,
                'rubro_ubo_id'   => $prov->rubro_ubo_id,
                'clave'          => $prov->clave,
                'nombre'         => $prov->nombre,
                'tipo_compra'    => $prov->tipo_compra,
                'volumen_kg_lt'  => $vol,
                'importe_pesos'  => $pesos,
                'unitario'       => $vol != 0 ? round($pesos / $vol, 6) : 0.0,
            ];
        })->values();

        // 1. Cálculos de "DETERMINACIÓN DEL COSTO DE VENTA UBO"
        $invInicialVol = round((float) $costo->inv_inicial_vol, 4);
        $invInicialUni = $invInicialVol != 0 ? round($invInicialPesos / $invInicialVol, 6) : 0.0;

        $comprasNetasPesos = round($comprasBrutasPesos - $notasCreditoPesos - $desctos706Pesos, 4);
        $comprasUni        = $comprasBrutasVol != 0 ? round($comprasNetasPesos / $comprasBrutasVol, 6) : 0.0;

        $autoconsumoVol = round((float) $costo->autoconsumo_vol, 4);
        $autoconsumoUni = $autoconsumoVol != 0 ? round($autoconsumoPesos / $autoconsumoVol, 6) : 0.0;

        $disponiblePesos = round($invInicialPesos + $comprasNetasPesos - $autoconsumoPesos, 4);
        $disponibleVol   = round($invInicialVol + $comprasBrutasVol - $autoconsumoVol, 4);
        $disponibleUni   = $disponibleVol != 0 ? round($disponiblePesos / $disponibleVol, 6) : 0.0;

        $invFinalVol = round((float) $costo->inv_final_vol, 4);
        $invFinalUni = $invFinalVol != 0 ? round($invFinalPesos / $invFinalVol, 6) : 0.0;

        $costoVentaPesos = round($disponiblePesos - $invFinalPesos, 4);
        $costoVentaVol   = round($disponibleVol - $invFinalVol, 4);
        $costoVentaUni   = $costoVentaVol != 0 ? round($costoVentaPesos / $costoVentaVol, 6) : 0.0;

        // Validación contra Contabilidad (Cta 802 y Cta 706)
        $difContabilidad = round(
            $costoVentaPesos + $planContraPesos - $costo802Pesos + $desctos706Pesos,
            4
        );

        // 2. Cálculos de "Eficiencia Operativa"
        $subtotalVentasVol = (float) CedulaVentaDetalle::where('periodo_id', $periodo->id)
            ->whereIn('rubro_ubo_id', [2, 3, 4, 5, 6, 7])
            ->sum('volumen_kg_lt');
        $ventasInterciasVol = (float) CedulaVentaDetalle::where('periodo_id', $periodo->id)
            ->where('rubro_ubo_id', 9)
            ->where('es_efe', false)
            ->sum('volumen_kg_lt');
        $totalVentasVol = round($subtotalVentasVol + $ventasInterciasVol, 4);

        $ventasEfeVol = round((float) CedulaVentaDetalle::where('periodo_id', $periodo->id)
            ->where('es_efe', true)
            ->sum('volumen_kg_lt'), 4);

        $segunInformeDiarioVol  = round((float) $periodo->eficiencia_informe_diario_vol, 4);
        $eficienciaOperativaVol = round($totalVentasVol - $costoVentaVol, 4);
        // En el Excel C-COSTO, el % de Eficiencia Operativa = Según Informe Diaria / Total Ventas Volumen
        $eficienciaPorcentaje   = $totalVentasVol != 0
            ? round($segunInformeDiarioVol / $totalVentasVol, 6)
            : 0.0;
        $diferenciaEficiencia   = round(($eficienciaOperativaVol - $segunInformeDiarioVol) - $ventasEfeVol, 4);

        return [
            'unidad_operativa' => $periodo->unidadOperativa,
            'periodo'          => [
                'id'      => $periodo->id,
                'anio'    => $periodo->anio,
                'mes'     => $periodo->mes,
                'estatus' => $periodo->estatus,
            ],
            'catalogo_proveedores'  => $proveedores,
            'embarques_por_seccion' => $porSeccion,
            'secciones_compras'     => [
                'compras_invalle_soni'  => $secInvalle,
                'compras_terceros'      => $secTerceros,
                'otros_ajustes'         => $secOtros,
                'nota_credito_tragamex' => $secTragamex,
                'compras_en_transito'   => $secTransito,
                'total_compras'         => [
                    'volumen_kg_lt' => $comprasBrutasVol,
                    'importe_pesos' => $comprasBrutasPesos,
                    'unitario'      => $comprasBrutasVol != 0 ? round($comprasBrutasPesos / $comprasBrutasVol, 6) : 0.0,
                ],
                'plan_en_contra'        => [
                    'seccion'   => 'PLAN_EN_CONTRA',
                    'renglones' => $secPlanContra['renglones'],
                    'subtotal'  => [
                        'volumen_kg_lt' => $planContraVol,
                        'importe_pesos' => $planContraPesos,
                    ],
                ],
                'notas_credito_compras' => [
                    'seccion'   => 'NOTAS_CREDITO_COMPRAS',
                    'renglones' => $secNotasCredito['renglones'],
                    'subtotal'  => [
                        'volumen_kg_lt' => $notasCreditoVol,
                        'importe_pesos' => $notasCreditoPesos,
                    ],
                ],
            ],
            'resumen_por_proveedor' => $resumenProveedores,
            'determinacion_costo'   => [
                'inventario_inicial' => [
                    'cuenta' => '114.0',
                    'pesos'  => round($invInicialPesos, 2),
                    'vol'    => $invInicialVol,
                    'uni'    => $invInicialUni,
                ],
                'compras' => [
                    'compras_brutas_pesos' => round($comprasBrutasPesos, 2),
                    'pesos'                => round($comprasNetasPesos, 2),
                    'vol'                  => $comprasBrutasVol,
                    'uni'                  => $comprasUni,
                ],
                'notas_credito_pesos'     => round($notasCreditoPesos, 2),
                'descuentos_compra_pesos' => round($desctos706Pesos, 2),
                'autoconsumo' => [
                    'cuenta' => '0806-0003-0001-0001',
                    'pesos'  => round($autoconsumoPesos, 2),
                    'vol'    => $autoconsumoVol,
                    'uni'    => $autoconsumoUni,
                ],
                'disponible' => [
                    'pesos' => round($disponiblePesos, 2),
                    'vol'   => $disponibleVol,
                    'uni'   => $disponibleUni,
                ],
                'inventario_final' => [
                    'cuenta' => '114.0',
                    'pesos'  => round($invFinalPesos, 2),
                    'vol'    => $invFinalVol,
                    'uni'    => $invFinalUni,
                ],
                'costo_de_venta' => [
                    'pesos' => round($costoVentaPesos, 2),
                    'vol'   => $costoVentaVol,
                    'uni'   => $costoVentaUni,
                ],
                'validacion_contabilidad' => [
                    'compras_plan_en_contra_pesos' => round($planContraPesos, 2),
                    'costo_segun_contabilidad_802' => round($costo802Pesos, 2),
                    'descuentos_compra_706_pesos'  => round($desctos706Pesos, 2),
                    'diferencia_vs_contabilidad'   => round($difContabilidad, 2),
                    'estatus'                      => abs($difContabilidad) < 5.0 ? 'OK' : 'ERROR',
                ],
            ],
            'eficiencia_operativa' => [
                'total_ventas_vol'      => $totalVentasVol,
                'eficiencia_vol'        => $eficienciaOperativaVol,
                'eficiencia_porcentaje' => $eficienciaPorcentaje,
                'segun_informe_diario'  => $segunInformeDiarioVol,
                'diferencia_rto_efe'    => $ventasEfeVol,
                'diferencia_final'      => $diferenciaEficiencia,
                'estatus'               => abs($diferenciaEficiencia) < 5.0 ? 'OK' : 'ERROR',
            ],
        ];
    }
}
