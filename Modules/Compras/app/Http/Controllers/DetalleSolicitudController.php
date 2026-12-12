<?php

namespace Modules\Compras\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Compras\Models\DetalleSolicitud;
use Modules\Compras\Models\DocumentosOrdenesCompra;
use Modules\Compras\Services\CfdiService;
use Modules\Compras\Services\OrdenCompraService;

/**
 * Controlador para la modificación, inserción y confirmación de partidas o renglones en solicitudes de compra.
 */
class DetalleSolicitudController extends Controller
{

    /**
     * Inicializa los servicios CFDI y de órdenes de compra.
     *
     * @param CfdiService $cfdiService
     * @param OrdenCompraService $ordenCompraService
     */
    public function __construct(
        protected CfdiService $cfdiService,
        protected OrdenCompraService $ordenCompraService
        ) {}

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('compras::create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        //
    }

    /**
     * Show the specified resource.
     */
    public function show($id) {}

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        return view('compras::edit');
    }

    /**
     * Actualiza o crea detalles/partidas dentro de una solicitud de compra.
     *
     * @param Request $request
     * @param int|string $id ID de la solicitud de compra
     * @return \Illuminate\Http\JsonResponse
     */
    public function update(Request $request, $id)
    {
        $data = $request->all();

        /**
         * TODO: MDIFICARLO PARA QUE ACEPTE NUEVOS DETALLES
         * PREPARARLO PARA QUE MANEJE EL LOG DE EVENTOS
         */
        foreach ($data as $item) {
            if (isset($item['id'])) {
                $this->updateDetalleSolicitudCompra($item);
            } else {
                $this->storeDetalleSolicitudCompra($item, $id);
            }
        }

        return response()->json([
            "status" => 'success',
            "message" => 'Actualizado correctamente',
            "data" => []
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        //
    }
    
    /**
     * Crea un nuevo registro de detalle en la solicitud de compra.
     *
     * @param array $detalle Datos de la partida
     * @param int|string $idSolicitud ID de la solicitud de compra
     * @return void
     */
    private function storeDetalleSolicitudCompra($detalle, $idSolicitud,)
    {
        $detalleSolicitud = new DetalleSolicitud();
        $detalleSolicitud->cantidad = $detalle["cantidad"];
        $detalleSolicitud->descripcion = $detalle["descripcion"];
        $detalleSolicitud->observaciones = $detalle["observaciones"];
        $detalleSolicitud->cat_unidades_medida_id = $detalle["cat_unidades_medida_id"] ?? $detalle['unidadMedida'];
        $detalleSolicitud->solicitudes_compra_id = $idSolicitud;
        $detalleSolicitud->save();
    }

    /**
     * Actualiza una partida existente en la solicitud de compra.
     *
     * @param array $item Datos de la partida a actualizar
     * @return void
     */
    private function updateDetalleSolicitudCompra($item)
    {
        DetalleSolicitud::where('id', $item['id'])->update([
            'cantidad' => $item['cantidad'],
            'descripcion' =>  $item['descripcion'],
            'observaciones' =>  $item['observaciones'],
            // 'cat_unidades_medida_id' =>  $item['unidadMedida']['id'],
            'cat_unidades_medida_id' =>  $item['unidadMedida'],
            'solicitudes_compra_id' =>  $item['solicitudes_compra_id'],
            // 'img_referencia' =>  $item['img_referencia'],
            'confirmado' =>  $item['confirmado'],
        ]);
    }

}
