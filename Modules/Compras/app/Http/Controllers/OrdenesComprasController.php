<?php

namespace Modules\Compras\Http\Controllers;


use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Enums\EstatusOrdenCompra;
use App\Enums\EstatusSolicitud;
//Models
use Modules\Compras\Models\OrdenCompra;
use Modules\Compras\Models\DocumentosOrdenesCompra;
use Modules\Compras\Models\SolicitudesCompra;
use Modules\Compras\Models\Cotizaciones;
//Transformers
//Utilities
use Illuminate\Support\Facades\DB;

//Mailables
use Modules\Compras\Services\CambioEstatusService;
use Modules\Compras\Services\CotizacionesService;
use Modules\Compras\Services\OrdenCompraService;
use Modules\Compras\Transformers\OrdenCompraResource;
use Illuminate\Http\JsonResponse;

/**
 * Class OrdenesComprasController
 *
 * Controlador para la gestión y ciclo de vida de las Órdenes de Compra (OC).
 * Administra la generación, cambios de proveedor seleccionado, autorizaciones administrativas,
 * autorización a pago ante Tesorería, solicitud de surtido al proveedor y descargas/preview en PDF.
 *
 * @package Modules\Compras\Http\Controllers
 */
class OrdenesComprasController extends Controller
{
    /**
     * Servicio de dominio de órdenes de compra.
     *
     * @var OrdenCompraService
     */
    protected $ordenCompraService;

    /**
     * Servicio de cotizaciones y selección de proveedores.
     *
     * @var CotizacionesService
     */
    protected $cotizacionesService;

    /**
     * Servicio para la transición y sincronización de estatus.
     *
     * @var CambioEstatusService
     */
    protected $statusService;

    /**
     * Constructor con inyección de dependencias.
     *
     * @param OrdenCompraService $ordenCompraService
     * @param CotizacionesService $cotizacionesService
     * @param CambioEstatusService $statusService
     */
    public function __construct(
        OrdenCompraService $ordenCompraService,
        CotizacionesService $cotizacionesService,
        CambioEstatusService $statusService
    ) {
        $this->ordenCompraService = $ordenCompraService;
        $this->cotizacionesService = $cotizacionesService;
        $this->statusService = $statusService;
    }
    /**
     * Genera la orden de compra en la BD
     */
    public function store(Request $request)
    {

        try {
            DB::beginTransaction();
                $data =  $request->all();
                // Validar que la orden de compra no exista
                $ocExistente = $this->ordenCompraService->consultarOrdenCompraByCotizacion($data["cotizaciones_id"]);
                // Si existe solo se modifica
                if($ocExistente){
                    $cotizacion = Cotizaciones::where('solicitudes_compra_id', $data["id_solicitud_compra"])->first();
                        if ($cotizacion) {
                            // Quitar el proveedor seleccionado
                            $this->cotizacionesService->desmarcarCotizacionSeleccionada($data["cotizaciones_id"]);
                            //Asignarle nuevo proveedor seleccionado
                            $this->cotizacionesService->cotizacionProveedorSeleccionada($data['id_cotizacion_prov']);
                            $this->ordenCompraService->actualizarOrdenCompra($ocExistente, $data);
                        }
                }else{
                    $ocExistente = $this->ordenCompraService->storeOrden($data);
                    $this->cotizacionesService->cotizacionProveedorSeleccionada($data['id_cotizacion_prov']);
                }

                 $this->ordenCompraService->autorizarOrdenCompra($ocExistente->id);
                // $this->statusService->actStatusSolicitudToOrden($data['id_solicitud_compra'], $data);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Se ha actualizado correctamente',
                'data' => []
            ]);
        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Ocurrió un error inesperado',
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Recupera la orden de compra en base al id de cotización
     */
    public function show($id)
    {
        $cotizacion = Cotizaciones::where('solicitudes_compra_id', $id)->first();
        $ordenCompra = new OrdenCompraResource(OrdenCompra::with('cotizacion.SolicitudCompra.SistemaMantenimiento')->where('cotizaciones_id', $cotizacion->id)->first());

        return response()->json([
            'data' => $ordenCompra
        ]);

    }

    public function edit($id)
    {
        return view('compras::edit');
    }

    /**
     * Actualiza el estatus a pagado
     */
    public function update(Request $request, $id)
    {
        $idSc = $request->all();


        try {
            DB::beginTransaction();
                // Actualiza el estatus de OrdenCompra a 5 (Pagado)
                    $orden = OrdenCompra::find($id);
                    if ($orden) {
                        $orden->estatus = EstatusOrdenCompra::PAGADA;
                        $orden->save();
                    }

                    // Actualiza el estatus de SolicitudCompra a 7 (Pagado)
                    $solicitud = SolicitudesCompra::find($idSc);
                    if ($solicitud) {
                        $solicitud->estatus = EstatusSolicitud::PAGADA;
                        $solicitud->save();
                    }
            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Se ha realizado correctamente',
                'data' => $idSc
            ]);

        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Ocurrió un error inesperado',
                'error' => $e->getMessage()
            ]);
        }

    }

    /**
     * Actualiza el estatus de solicitud y orden de compra a cancelado
     */
    public function destroy($id)
    {
        try {
            DB::beginTransaction();

                SolicitudesCompra::where('id', $id)->update(['estatus' => EstatusSolicitud::CANCELADA]);

                $cotizacion = Cotizaciones::where('solicitudes_compra_id', $id)->first();

                OrdenCompra::where('cotizaciones_id', $cotizacion->id)->update(['estatus' => EstatusOrdenCompra::CANCELADA]);

            DB::commit();
            return response()->json([
                'status' => 'success',
                'message' => 'Se ha realizado correctamente',
                'data' => []
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Ocurrió un error inesperado',
                'error' => $e->getMessage()
            ]);

        }
    }

    /**
     * Rechaza formalmente la orden de compra y cancela la solicitud de compra asociada.
     *
     * @param  Request  $request  Contiene 'id' (de solicitud) y 'razonCancelacion'.
     */
    public function rechazarOrdenCompra(Request $request)
    {
        $data = $request->all();

        try {
            DB::beginTransaction();

            $solicitud = SolicitudesCompra::find($data['id']);
            if ($solicitud) {
                $solicitud->estatus = EstatusSolicitud::CANCELADA;
                $solicitud->razon_cancelacion = $data['razonCancelacion'];
                $solicitud->save();
            }


            $cotizacion = Cotizaciones::where('solicitudes_compra_id', $data['id'])->first();


            if ($cotizacion) {
                $orden = OrdenCompra::where('cotizaciones_id', $cotizacion->id)->first();
                if ($orden) {
                    $orden->estatus = EstatusOrdenCompra::CANCELADA;
                    $orden->razon_cancelacion = $data['razonCancelacion'];
                    $orden->save();
                }
            }


            DB::commit();
            return response()->json([
                'status' => 'success',
                'message' => 'Se ha realizado correctamente',
                'data' => []
            ]);

        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Ocurrió un error inesperado',
                'error' => $e->getMessage()
            ]);

        }
    }

    /**
     * Envía la orden de compra en formato PDF al correo del proveedor seleccionado.
     *
     * @param  int  $idOrdenCompra  ID de la orden de compra.
     * @param  string|null  $rutaComPago  Ruta del comprobante de pago si aplica.
     * @return void
     */
    public function enviarCorreoSurtido($idOrdenCompra, $rutaComPago = null){

        $this->ordenCompraService->enviarCorreoSurtido($idOrdenCompra, $rutaComPago);
    }

    /**
     * Marca la solicitud como autorizada y envía un correo al proveedor seleccionado
     */
    public function autorizarOrden(Request $request)
    {
        $data = $request->all();
        $idOc = $data['idOrdenCompra'];

        try {
            DB::beginTransaction();

                $this->ordenCompraService->autorizarOrdenCompra($idOc);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Se ha autorizado correctamente',
                'data' => []
            ]);

        } catch (\Exception $e) {

            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Ocurrió un error inesperado',
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Lee el contenido de archivos xml en el servidor y le envía los datos al frontend
     * Probablemente en desuso
     */
    public function leerXML($id)
    {
        // Recupera las ruta del xml en el servidor
        $rutas = DocumentosOrdenesCompra::where('orden_compra_id', $id)->get('ruta_xml_factura');

        $contenidosXML = [];
        // Recupera los contenido de los XML
         foreach($rutas as $ruta){
            $rutaXML =  storage_path('app/' . $ruta['ruta_xml_factura']);
            if (file_exists($rutaXML)) {
                $contenidoXML = file_get_contents($rutaXML);
                $contenidosXML[] = $contenidoXML;
            }
            else{
                return response()->json(['message' => 'Archivo no encontrado']);
            }
         }

        // Envía el contenido hacia el fronted en json
          return response()->json(['contenidos' => $contenidosXML], 200)
              ->header('Content-Type', 'application/json');
        // return $contenidosXML;

    }

    /**
     * Autoriza la orden de compra para pase a pago ante Tesorería/Finanzas.
     *
     * @param  Request  $request  Contiene 'id' de la orden de compra.
     */
    public function autorizarOrdenPago(Request $request){

        $data = $request->all();

        $this->statusService->actStatusOrdenSolicitud($data['id'], EstatusOrdenCompra::SOLICITADO_PAGO, EstatusSolicitud::SOLICITADO_PAGO);

        // if($orden->modo_pago == 1){
        //     $this->actStatusOrdenSolicitud( $data['id'], EstatusOrdenCompra::SOLICITADO_PAGO , EstatusSolicitud::SOLICITADO_PAGO);
        // }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Se ha solicitado el pago de la orden de compra'
        ]);

    }


    /**
     * Consulta para generar el formato interno de orden de compra
     */
    public function consultaDatosPDF($id)
    {
        return $this->ordenCompraService->getDataOrdenCompra($id);

    }

    /**
     * Descarga el archivo PDF oficial de la orden de compra.
     *
     * @param  int  $id  ID de la orden de compra.
     */
    public function descargarOrdenCompra($id)
    {
        $file = $this->consultaDatosPDF($id);
        $fileName = ''.$file['folioOrdenCompra'].'_'. $file['folioSolicitudCompra'].'.pdf';
        return response($file['archivoPDF'], 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $fileName . '"')
            ->header('X-Filename', $fileName)
            ->header('Access-Control-Expose-Headers', 'X-Filename');
    }

    /**
     * Genera la previsualización en el navegador (inline) del PDF de la orden de compra.
     *
     * @param  int  $id  ID de la orden de compra.
     */
    public function previewOrdenCompra($id)
    {
        $file = $this->consultaDatosPDF($id);
        $fileName = ''.$file['folioOrdenCompra'].'_'. $file['folioSolicitudCompra'].'.pdf';
        return response($file['archivoPDF'], 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="' . $fileName . '"')
            ->header('Cache-Control', 'no-cache, must-revalidate')
            ->header('Pragma', 'no-cache')
            ->header('X-Filename', $fileName)
            ->header('Access-Control-Expose-Headers', 'X-Filename');
    }

    /**
     * Solicita formalmente el surtido al proveedor, notificando por correo y avanzando a EN_SURTIDO.
     *
     * @param  Request  $request  Contiene 'id_orden_compra' y 'tipo'.
     */
    public function  solicitarSurtido(Request $request){
        $data = $request->all();
        $idOrdenCompra = $data['id_orden_compra'];
        if($data['tipo'] == 1){
            $this->actStatusOrdenSolicitud($idOrdenCompra, EstatusOrdenCompra::EN_SURTIDO, EstatusSolicitud::EN_SURTIDO);
            $this->enviarCorreoSurtido($idOrdenCompra);
            return response()->json([
                'status' => 'success',
                'data' => [],
                'message' => 'Se marco la solicitud como en surtido y se envió tu solicitud de surtido por correo al proveedor '
            ]);
        }else{
            $this->actStatusOrdenSolicitud($idOrdenCompra, EstatusOrdenCompra::EN_SURTIDO, EstatusSolicitud::EN_SURTIDO);
            return response()->json([
                'status' => 'success',
                'data' => [],
                'message' => 'Se ha macado la solicitud como en surtido, ponte en contacto con tu proveedor'
            ]);
        }
    }

    /**
     * Sincroniza simultáneamente el estatus de la Orden de Compra y de la Solicitud de Compra.
     *
     * @param  int  $idOrdenCompra  ID de la orden de compra.
     * @param  int  $statusOrdenCompra  Nuevo estatus de orden de compra (\App\Enums\EstatusOrdenCompra).
     * @param  int  $estatusSolicitud  Nuevo estatus de solicitud (\App\Enums\EstatusSolicitud).
     * @return void
     */
    public function actStatusOrdenSolicitud($idOrdenCompra, $statusOrdenCompra, $estatusSolicitud){
        $this->statusService->actStatusOrdenSolicitud($idOrdenCompra, $statusOrdenCompra, $estatusSolicitud);
    }

    /**
     * Marca la orden de compra y su solicitud vinculada como completamente finalizadas.
     *
     * @param  int  $idOrdenCompra  ID de la orden de compra.
     */
    public function markAsFinalizada($idOrdenCompra){

        $this->actStatusOrdenSolicitud($idOrdenCompra, EstatusOrdenCompra::FINALIZADA, EstatusSolicitud::FINALIZADA);

        return response()->json([
            'status' => 'success',
            'data' => [],
            'message' => 'Se ha marcado la solicitud como Finalizada'
        ]);
    }

    /**
     * Cambia el proveedor seleccionado ganador de la cotización y actualiza la orden de compra existente.
     *
     * @param  Request  $request  Contiene 'idSolicitudCompra' e 'idCotProv'.
     */
    public function cambiarProveedorSeleccionado(Request $request)
    {
        try {
            DB::beginTransaction();
            $data = $request->all();
            $idSolicitudCompra = $data['idSolicitudCompra'];
            $idCotizacionProveedor = $data['idCotProv'];

            $cotizacion = Cotizaciones::where('solicitudes_compra_id', $idSolicitudCompra)->first();
            if ($cotizacion) {
                // Quitar el proveedor seleccionado
                $this->cotizacionesService->desmarcarCotizacionSeleccionada($cotizacion->id);
                $this->cotizacionesService->cotizacionProveedorSeleccionada($idCotizacionProveedor);
                // Modificar la orden de compra que ya existía
                $ordenCompra =  OrdenCompra::where('cotizaciones_id', $cotizacion->id)->first();

                if ($ordenCompra) {
                    $this->ordenCompraService->actualizarOrdenCompra($ordenCompra, $data);
                }
            }
            DB::commit();
            return response()->json([
                'status' => 'success',
                'message' => 'El cambio se realizo correctamente',
                'data' => []
            ]);

        } catch (\Exception $e) {
            DB::rollback();

            return response()->json([
                'status' => 'error',
                'message' => 'Ocurrió un error inesperado',
                'error' => $e->getMessage()
            ]);
        }
    }
}
