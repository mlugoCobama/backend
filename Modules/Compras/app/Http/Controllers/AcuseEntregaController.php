<?php

namespace Modules\Compras\Http\Controllers;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Compras\Models\AcuseEntrega;
use Modules\Compras\Models\DetalleEntrega;

use Modules\Compras\Models\Cotizaciones;
use Modules\Compras\Models\OrdenCompra;
use Modules\Compras\Models\SolicitudesCompra;

use App\Enums\EstatusOrdenCompra;
use App\Enums\EstatusSolicitud;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Compras\Models\DetalleSolicitud;
use Modules\Compras\Services\AlmacenProductosService;
use Modules\Compras\Services\OrdenCompraService;
use Modules\Ucoip\Services\HardwareService;
use Modules\Ucoip\Services\ResguardosService;

/**
 * Controlador para la recepción y generación de acuses de entrega de órdenes de compra,
 * gestión de entradas a almacén y registro/asignación de hardware en inventario Ucoip.
 */
class AcuseEntregaController extends Controller
{

    /** @var HardwareService */
    protected $hardwareService;
    /** @var ResguardosService */
    protected $resguardoService;
    /** @var OrdenCompraService */
    protected $ocService;
    /** @var AlmacenProductosService */
    protected $almProService;

    /**
     * Inicializa los servicios dependientes para la gestión de acuses, hardware e inventario.
     *
     * @param HardwareService $hardwareService
     * @param ResguardosService $resguardoService
     * @param OrdenCompraService $ocService
     * @param AlmacenProductosService $almProService
     */
    public function __construct(
        HardwareService $hardwareService,
        ResguardosService $resguardoService,
        OrdenCompraService $ocService,
        AlmacenProductosService $almProService
    ){
        $this->hardwareService = $hardwareService;
        $this->resguardoService = $resguardoService;
        $this->ocService =  $ocService;
         $this->almProService =  $almProService;
    }
    /**
     * Muestra el listado de solicitudes de compra con sus detalles y cotizaciones asociadas.
     *
     */
    public function index()
    {
        $data = [];

        $solicitudesCompras =  SolicitudesCompra::get();

        foreach ($solicitudesCompras as $solicitud) {
            $detalles = $solicitud->DetallesSolicitud;
            $cotizaciones = $solicitud->Cotizaciones;

            $data["solicitud $solicitud->folio"] = $solicitud;
            $data["solicitud $solicitud->folio"]['detalles'] =  $detalles;
            $data["solicitud $solicitud->folio"]['cotización'] = $cotizaciones;
        }

        return response()->json([
            'data' => $data
        ]);

    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('compras::create');
    }

    /**
     * Registra un nuevo acuse de entrega, ingresa mercancía a almacén y registra hardware en inventario si aplica.
     *
     * @param Request $request
     */
    public function store(Request $request)
{
    try {

        DB::beginTransaction();

        $userId = $request->user()->id;

        $validated = $request->validate([
            'archivo'           => 'required|file|mimes:pdf',
            'observaciones'     => 'nullable|string',
            'orden_compra_id'   => 'required|integer',
            'usuario_destino'   => 'required|integer',
            'intercompania'     => 'required|integer',
            'proceso'           => 'required'
        ]);

        $proceso = json_decode($validated['proceso'], true);

        $detallesEntrada = $proceso['detalles_entrada'] ?? [];
        $inventario = $proceso['inventario'] ?? [];
        $requiereInventario = $proceso['requiereInventario'] ?? false;
        $asignarEquipo = $proceso['asing_equipo_usuario'] ?? false;

        $ordenCompraId =  $validated['orden_compra_id'];

        $file = $request->file('archivo');


        // guardar acuse
        $this->storeAcuse($ordenCompraId,$file,$validated);
        // ingresar almacén
        $this->ingresarAlmacen(json_encode($detallesEntrada), $userId, $validated['intercompania'] );
        // guardar inventario solo si aplica
        if($requiereInventario && count($inventario) > 0){
            $this->guardarInventario($inventario, $validated['intercompania']);
        }

        $esEntregaCompleta = $this->ocService->esEntregaCompleta($ordenCompraId);


         $this->ocService->actStatusOrdenSolicitud($ordenCompraId,EstatusOrdenCompra::ENTREGADA,EstatusSolicitud::ENTREGADA,$esEntregaCompleta);

        DB::commit();

        return response()->json([
            'status'=>'success',
            'message'=>'Acuse creado correctamente',
            'data'=> [],
            'esEntragaCompleta' => $esEntregaCompleta
        ]);

    }
    catch(\Throwable $e){

        DB::rollBack();

        return response()->json([
            'status'=>'error',
            'message'=>$e->getMessage()
        ],500);

    }
}



    /**
     * Obtiene los detalles de la solicitud de compra para validación de entregas en almacén.
     *
     * @param int|string $id ID de la solicitud de compra
     */
    public function show($id)
    {
        $detalles = (DetalleSolicitud::where('solicitudes_compra_id', $id)
        ->with('unidadMedida')
        ->with('almacenCompras.salidas')
                ->confirmadas()
                ->get());

        $todasEnCero = $detalles->every(function ($detalle) {
            //existencia registrada en la tabla almacen
            $existencias = $detalle->almacenCompras->existencia ?? 0;
            //material que ya fue entregado y que fue usado
            $salidasDetalle = $detalle->almacenCompras?->salidas ? $detalle->almacenCompras->salidas->sum('cantidad') : 0;
            $materialEntregado = $existencias + $salidasDetalle;

            // $detalle->almacenCompras->existencia = $materialEntregado;

            return ($detalle->cantidad - $materialEntregado) <= 0;
        });


        return response()->json([
            'status' => 'success',
            'data' => $detalles,
            'todasEnCero' => $todasEnCero,
            'message' => 'Datos obtenidos correctamente'
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        return view('compras::edit');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id): RedirectResponse
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        //
    }


    /**
     * Recupera un archivo relacionado con una orden de compra desde el servidor.
     *
     * @param int $id ID de la orden de compra.
     * @param string $file Nombre del archivo que se desea recuperar.
     */
    public function getFile($id, $file)
    {
        $fileName = basename($file);
        $path = storage_path("app/acuses/{$id}/{$fileName}");
        if (!File::exists($path)) {
            abort(404);
        }
        return response()->file($path);
    }

    /**
     * Almacena físicamente el archivo PDF del acuse y crea el registro en base de datos.
     *
     * @param int $ordenCompraId ID de la orden de compra
     * @param  $file Archivo PDF subido
     * @param array $validated Datos validados de la petición
     * @return void
     */
    public function storeAcuse($ordenCompraId, $file, $validated){
        $fechaSubida = now()->format('Y-m-d');
        $nombreArchivo = "entrega_orden_{$ordenCompraId}_{$fechaSubida}." . $file->getClientOriginalExtension();

        $carpeta = 'acuses/' . $ordenCompraId;
        $rutaArchivo = $file->storeAs($carpeta, $nombreArchivo);

        $acuse = new AcuseEntrega();
        $acuse->ruta = $rutaArchivo;
        $acuse->comentario = $validated['observaciones'];
        $acuse->fecha = Carbon::now()->format('Y-m-d');
        $acuse->orden_compra_id = $validated['orden_compra_id'];
        $acuse->save();
    }

    /**
     * Registra el ingreso de mercancía en el almacén por cada detalle de solicitud y actualiza stock.
     *
     * @param string $dataDetalles JSON con los detalles de entrada
     * @param int $idUsuario ID del usuario que registra la entrada
     * @param int|null $intercompania Clave intercompañía de la empresa
     */
    public function ingresarAlmacen($dataDetalles,  $idUsuario, $intercompania = null){
        $datos = json_decode($dataDetalles, true);
        foreach ($datos as  $dato) {
            $itemAlmacen = DetalleEntrega::where('com_detalle_solicitud_id', $dato['id'])->first();
            if(!$itemAlmacen){
                $itemAlmacen = new DetalleEntrega();
            }
            $itemAlmacen->fecha_actualizacion = Carbon::now()->format('Y-m-d');
            $itemAlmacen->existencia = $this->calcularExistencia( $dato['id'], $dato['recibidos'], 1 );
            $itemAlmacen->cantidad = $dato['cantidad'];
            $itemAlmacen->com_detalle_solicitud_id = $dato['id'];
            $itemAlmacen->codigo_producto = null;
            $itemAlmacen->id_usuario = $idUsuario;
            $itemAlmacen->save();
            if($itemAlmacen->existencia == $itemAlmacen->cantidad){
                $this->updateStatusAlmacen($dato['id'], 1);
            }


            if($dato['producto_id'] && $intercompania){
                $almProducto = $this->almProService->updateStockAlmPro($intercompania, $dato['producto_id'], $dato['cantidad'], 'e');
                $this->almProService->storeMovimientoAlmacen($dato['cantidad'], $almProducto->id, 'e', $itemAlmacen->id, null, '',  $idUsuario);
            }
        }

    }

    /**
     * Calcula la existencia acumulada para un detalle de entrega.
     *
     * @param int $idDetalle ID del detalle de solicitud
     * @param float|int $valorEntrante Cantidad recibida
     * @param int $tipo Factor multiplicador (+1 entrada, -1 salida)
     * @return float|int
     */
    public function calcularExistencia( $idDetalle,  $valorEntrante, $tipo){
        $itemAlmacen = DetalleEntrega::where('com_detalle_solicitud_id', $idDetalle)->first();
        if($itemAlmacen){
            $existencia = $itemAlmacen->existencia + ($valorEntrante * $tipo);
        }else{
            $existencia = ($valorEntrante * $tipo);
        }
        return $existencia;
    }

    /**
     * Actualiza el estatus de almacén en el detalle de la solicitud.
     *
     * @param int $idDetSol ID del detalle de solicitud
     * @param int $status Nuevo estatus (1 = surtido completo)
     */
    public function updateStatusAlmacen($idDetSol, $status)
    {
        $detalle = DetalleSolicitud::find($idDetSol);
        $detalle->estatus_almacen = $status;
        $detalle->save();
    }

    public function generarEntrada(){

    }

    /**
     * Registra piezas de hardware en el módulo Ucoip e implementa la asignación a usuarios o PCs.
     *
     * @param array $inventario Lista de dispositivos/activos a registrar
     * @param int $intercompania Clave intercompañía
     */
    public function guardarInventario(array $inventario, $intercompania)
    {

        foreach($inventario as $activo){
            $almacen = DetalleEntrega::where('com_detalle_solicitud_id',$activo['detalleId'])->first();

            $hardware = $this->hardwareService
            ->storeHardware([
                'marca'=>$activo['marca'] ?? 'N/D',
                'modelo'=>$activo['modelo'] ?? 'N/D',
                'no_serie'=>$activo['serie'] ?? 'N/D',
                'cat_hardware_id' => $activo['tipo']['id'],
                'mac'=>$activo['mac'] ?? null,
                'memoria_ram'=>$activo['ram'] ?? null,
                'disco_duro'=>$activo['disco'] ?? null,
                'procesador'=>$activo['procesador'] ?? null,
                'caracteristicas'=>$activo['caracteristicas'] ?? '',
                'observaciones'=>$activo['observaciones'] ?? '',
                'estado'=>1,
                'cat_empresa_id'=> 15,
                'almacen_compra_id' => $almacen?->id ?? null
            ]);

            if(!empty($activo['usuario_asignar'])){
                if(!$activo['asing_equipo_usuario']){
                    $this->resguardoService->asignarRecurso($hardware->id,null,$activo['usuario_asignar']);
                }else{
                    $equipoUsuario = $this->resguardoService->getPcUsuario($activo['usuario_asignar']);

                    if(!empty($equipoUsuario)){
                        $this->resguardoService->asignarRecursoPc($equipoUsuario[0]->ucoip_hardware_id, $activo['detalleId']);

                    }
                }
            }
        }
    }


}
