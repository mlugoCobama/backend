<?php

namespace Modules\Compras\Http\Controllers;

use App\Enums\EstatusOrdenCompra;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Enums\EstatusSolicitud;
use App\Helpers\NotificationHelper;
use App\Models\UserTwoFactor;
//Models
use Modules\Compras\Models\Cotizaciones;
use Modules\Compras\Models\CotizacionesProveedores;
use Modules\Compras\Models\Proveedores;
use Modules\Compras\Models\DetallesCotizacion;
//Transformers

//Utilities
use Exception;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;

use Modules\Compras\Models\SolicitudesCompra;
use Modules\Compras\Services\CambioEstatusService;
use Modules\Compras\Services\CotizacionesService;
use Illuminate\Http\JsonResponse;
use Modules\Compras\Models\ObservacionCotizacion;
use Modules\Compras\Transformers\CotizacionesResource;

/**
 * Class CotizacionesController
 *
 * Controlador para la gestión y captura de cotizaciones de proveedores.
 * Administra la captura matricial de importes unitarios, adjuntos de cotización en PDF,
 * autorización del proveedor ganador, reanudación del proceso de recotización y carga extemporánea.
 *
 * @package Modules\Compras\Http\Controllers
 */
class CotizacionesController extends Controller
{
    /**
     * Servicio de actualización de estados de solicitud y orden de compra.
     *
     * @var CambioEstatusService
     */
    protected $statusService;

    /**
     * Servicio de reglas de negocio para cotizaciones.
     *
     * @var CotizacionesService
     */
    protected $cotizacionesService;

    /**
     * Constructor con inyección de dependencias.
     *
     * @param CambioEstatusService $statusService
     * @param CotizacionesService $cotizacionesService
     */
    public function __construct(
        CambioEstatusService $statusService,
        CotizacionesService $cotizacionesService
    ) {
        $this->statusService = $statusService;
        $this->cotizacionesService = $cotizacionesService;
    }

    /**
     * Guarda los importes unitarios de la cotización.
     * Si tiene archivos los guarda en la base de datos.
     */
    public function store(Request $request)
    {
        $data = $request->all();

        try {
            DB::beginTransaction();
            if (isset($data['precios'])) {
                foreach ($data['precios'] as $detalleId => $proveedores) {
                    foreach ($proveedores as $proveedorId => $precio) {
                        $detalleCotizacion = DetallesCotizacion::where('detalle_solicitud_id', $detalleId)
                            ->where('cotizaciones_proveedores_proveedores_id', $proveedorId)
                            ->first();

                        if ($detalleCotizacion) {
                            $detalleCotizacion->importe_unitario = $precio;
                            $detalleCotizacion->save();
                        } else {
                            $detalleCotizacion = new DetallesCotizacion();
                            $detalleCotizacion->detalle_solicitud_id = $detalleId;
                            $detalleCotizacion->cotizaciones_proveedores_proveedores_id = $proveedorId;
                            $detalleCotizacion->importe_unitario = $precio;
                            $detalleCotizacion->save();
                        }
                    }
                }
            }

            if ($request->hasFile('files')) {
                foreach ($request->file('files') as $cotizacionProveedorId => $file) {
                    $this->storeDocCotizacion($cotizacionProveedorId, $file);
                }
            }

            if (isset($data['comentarios'])) {
                foreach ($data['comentarios'] as $cotizacionProveedorId => $comentario) {
                    $cotProv =  CotizacionesProveedores::find($cotizacionProveedorId);
                    if($cotProv){
                        $cotProv->observaciones = $comentario;
                        $cotProv->save();
                    }
                }
            }

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Tu cotización, se ha guardado correctamente',
                'data' => []
            ]);
        } catch (\Exception $e) {
            DB::rollback();
            return response()->json([
                'status' => 'error',
                'message' => 'Error al guardar los datos',
                'error' => $e->getMessage()
            ]);
        }
    }


    /**
     * Recupera información de la cotización con sus detalles
     */
    public function show($id)
    {
        //recupera datos de la cotización
        $cotizacion = Cotizaciones::with('comentarios')->where('solicitudes_compra_id', $id)
            ->first(['id', 'consideraciones', 'solicitudes_compra_id']);

        // Recupera los detalles de las cotizaciones-proveedores asociadas a la cotización
        if ($cotizacion) {
            $data = CotizacionesProveedores::where('cotizaciones_id', $cotizacion->id)->with([
                'proveedores_id:id,nombre,correo',
                'proveedores_id.datosPago',
                'detalles:id,importe_unitario,detalle_solicitud_id,cotizaciones_proveedores_proveedores_id',
                'detalles.detalle_solicitud'
                ])
                ->get(['id', 'proveedores_id', 'cotizaciones_id', 'ruta', 'seleccionado', 'autorizado', 'contacto_id', 'auto_gg', 'auto_admin', 'compras', 'observaciones']);

            // Regreso el objeto data con los detalles y
            //data cotización con la información de la cotización.
            return response()->json([
                'status' => 'success',
                'data' => $data,
                'dataCotizacion' => new CotizacionesResource($cotizacion)
            ]);
        } else {
            return response()->json([
                'status' => 'error',
                'message' => 'Cotización no encontrada',
                'data' => []
            ]);
        }
    }


    /**
     * Actualiza el estatus de la cotización seleccionada
     * Actualiza el status de la solicitud de compra
     */
    public function update(Request $request, $id)
    {
        $data = $request->all();
        $idSc = $data['0'];
        $cotProv = CotizacionesProveedores::find($id);
        $cotProv->seleccionado = 1;
        $cotProv->save();

        $solicitudCompra = SolicitudesCompra::find($idSc);
        $solicitudCompra->estatus = EstatusSolicitud::EN_ORDEN_COMPRA;
        NotificationHelper::sendNotificationEstatusChange($solicitudCompra->id, 'En Orden de Compra');
        $solicitudCompra->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Se ha actualizado correctamente',
            'data' => ''
        ]);
    }


    public function destroy($id)
    {
        //
    }

    /**
    * Genera un nuevo folio consecutivo para cotizaciones.
    *
    */
    public function generarFolioCo()
    {
        $ultimaCotizacion = Cotizaciones::orderBy('id', 'desc')->first('folio');
        if ($ultimaCotizacion) {
            $ultimoFolio = $ultimaCotizacion->folio;
            $numero = intval(substr($ultimoFolio, 3)) + 1;
        } else {
            $numero = 1;
        }
        $nuevoFolio = 'CO-' . str_pad($numero, 5, '0', STR_PAD_LEFT);
        return response()->json(['nuevoFolio' => $nuevoFolio]);
    }

    /**
    * Recupera un archivo almacenado en el servidor relacionado con una cotización específica.
    *
    * @param int $id El ID de la cotización asociada.
    * @param string $file El nombre del archivo que se desea recuperar.
    */
    public function getFile($id, $file)
    {
        $fileName = basename($file);
        $path = storage_path("app/cotizaciones/{$id}/{$fileName}");
        if (!File::exists($path)) {
            abort(404);
        }

        return response()->file($path);
    }


    /**
     * Marca la cotización de un proveedor como formalmente autorizada para proceder a la orden de compra.
     *
     * @param  int  $idCotizacion  ID del registro cotización-proveedor (\Modules\Compras\Models\CotizacionesProveedores).
     */
    public function autorizarCotizacion($idCotizacion){
        CotizacionesProveedores::where('id', $idCotizacion)->update(['autorizado' => 1]);
        return response()->json([
            'status' => 'Success',
            'message' => 'Actualizado con exito',
            'data' => []
        ]);
    }

    /**
     * Limpia las autorizaciones previas y regresa la solicitud al estatus 1 cuando supera el límite económico permitido.
     *
     * @param  int  $id  ID de la solicitud de compra.
     */
    public function limpiarAutorizaciones($id, Request $request){
        $solicitudCompra = SolicitudesCompra::find($id);
        $solicitudCompra->auto_admin = 0;
        $solicitudCompra->auto_gg = 0;
        $solicitudCompra->estatus = 1;
        $solicitudCompra->save();

        $cotProv =  CotizacionesProveedores::find($request->cotizacion['id']);
        $cotProv->compras = 1;
        $cotProv->save();


        NotificationHelper::sendNotificationEstatusChange($solicitudCompra->id, 'Se requiere su autorizacion para esta solicitud de compra');

        return response()->json([
            'status' => 'success',
            'message' => 'Actualizado con exito',
            'data' => []
        ]);
    }

    /**
     * Almacena físicamente el archivo PDF de la cotización recibida de un proveedor.
     *
     * @param  int  $cotizacionProveedorId  ID del registro de cotización-proveedor.
     * @param  UploadedFile  $file  Archivo PDF/imagen de la cotización.
     */
    public function storeDocCotizacion($cotizacionProveedorId, $file){
        $cotizacionProveedor = CotizacionesProveedores::find($cotizacionProveedorId);

        if ($cotizacionProveedor) {
            $folderPath = 'cotizaciones/' . $cotizacionProveedor->cotizaciones_id;
            $fileName = $cotizacionProveedor->proveedores_id.'_'.time(). '.' . $file->getClientOriginalExtension();

            $path = $file->storeAs($folderPath, $fileName);

            $cotizacionProveedor->update(['ruta' => $path]);
        } else {
            throw new Exception("Cotizacion-Proveedor con ID {$cotizacionProveedorId} no encontrada");
        }
    }


    /**
     * Permite subir un documento de cotización extemporáneo justificando la oferta.
     *
     * @param  Request  $request  Petición con el array de archivos 'files'.
     */
    public function uploadOutTimeCotizacion(Request $request){
        if ($request->hasFile('files')) {
            foreach ($request->file('files') as $cotizacionProveedorId => $file) {

                $this->storeDocCotizacion($cotizacionProveedorId, $file);
            }

            return response()->json([
                "status" => "success",
                'data' => [],
                'message' => 'Cotización subida correctamente'
            ]);
        }
        return response()->json([
            "status" => "error",
            'data' => [],
            'message' => 'No contiene archivo'
        ]);
    }

    /**
     * Reabre el proceso de cotización para una solicitud, desmarcando el proveedor ganador y regresando a EN_COTIZACION.
     *
     * @param  int  $idSolictud  ID de la solicitud de compra.
     */
    public function recotizar($idSolictud){
        $solicitudActualizada = $this->statusService->actStatusSolicitudOrden($idSolictud, EstatusSolicitud::EN_COTIZACION, EstatusOrdenCompra::EN_ORDEN_COMPRA);

        $this->cotizacionesService->desmarcarCotizacionSeleccionada($solicitudActualizada['idCotizacion']);

        return response()->json([
            'status' => 'success',
            'data' => [],
            'message' => 'La solicitud ha sido devuelta para su re cotización'
        ]);
    }

    public function devolveraCotizacion($idSolictud, Request $request){
        $solicitudActualizada = SolicitudesCompra::with('Cotizaciones')->find($idSolictud);

        if($solicitudActualizada){
            $solicitudActualizada->auto_admin = 0;
            $solicitudActualizada->auto_gg = 0;
            $solicitudActualizada->estatus = EstatusSolicitud::EN_COTIZACION;
            $solicitudActualizada->save();

            if($solicitudActualizada->cotizaciones){
                $idCotizacion = $solicitudActualizada->cotizaciones->id;

                $this->cotizacionesService->desmarcarCotizacionSeleccionada($idCotizacion);

                if (!empty($request->observacion)) {
                    $motivo = new ObservacionCotizacion();
                    $motivo->cotizacion_id   = $idCotizacion;
                    $motivo->user_id         = $request->user()->id;
                    $motivo->motivo          = $request->observacion;
                    $motivo->tipo_movimiento = 'Solicitud Recotizacion';
                    $motivo->fecha           = now();
                    $motivo->save();
                }
            }
        }


        return response()->json([
            'status' => 'success',
            'data' => [],
            'message' => 'La solicitud ha sido devuelta para su re cotización'
        ]);
    }


    public function storeAutorizacionCotizacion(Request $request)
    {
        $request->validate([
            'cotizacion'      => 'required',
            'solicitudCompra' => 'required',
            'autoriza'        => 'required|in:auto_admin,auto_gg',
            'motivo'          => 'nullable|string',
            'useOtp'          => 'nullable'
        ]);

        $campoAutoriza = $request->autoriza;
        $cotizacionId  = $request->cotizacion['cotizaciones_id'];

        $userId = $request->user()->id;
        $utf = UserTwoFactor::where('external_user_id', $request->user()->id)->first() ?? null;
        $roles = array_filter(array_map('trim', explode(',', $utf->field_access ?? '')),'strlen');
        $puedeAutorizar = in_array($campoAutoriza, $roles, true) || $request->useOtp == false;

        if(!$puedeAutorizar){
            return response()->json([
                'status'  => 'error',
                'message' => 'El codigo ingresado no es valido para esta autorizacion',
                'data'    => []
            ]);
        }

        DB::transaction(function () use ($request, $campoAutoriza, $cotizacionId, $userId) {
            $cotizacionProveedor = CotizacionesProveedores::find($request->cotizacion['id']);

            if ($cotizacionProveedor) {
                CotizacionesProveedores::where('cotizaciones_id', $cotizacionId)
                    ->update([$campoAutoriza => 0]);

                $cotizacionProveedor->{$campoAutoriza} = 1;
                $cotizacionProveedor->save();

                if (!empty($request->motivo)) {
                    $motivo = new ObservacionCotizacion();
                    $motivo->cotizacion_id   = $cotizacionId;
                    $motivo->user_id         = $userId;
                    $motivo->motivo          = $request->motivo;
                    $motivo->tipo_movimiento = 'Cambio de Proveedor';
                    $motivo->fecha           = now();
                    $motivo->save();
                }

                $tieneAdmin = CotizacionesProveedores::where('cotizaciones_id', $cotizacionId)
                    ->where('auto_admin', 1)
                    ->first();

                $tieneGG = CotizacionesProveedores::where('cotizaciones_id', $cotizacionId)
                    ->where('auto_gg', 1)
                    ->exists();

                if ($tieneAdmin && $tieneGG) {
                    CotizacionesProveedores::where('cotizaciones_id', $cotizacionId)->update(['autorizado'   => 0, 'seleccionado' => 0]);
                    $tieneAdmin->autorizado   = 1;
                    $tieneAdmin->seleccionado = 1;
                    $tieneAdmin->save();
                }
            }

            $solicitudCompra = SolicitudesCompra::find($request->solicitudCompra['id']);

            if ($solicitudCompra) {
                $solicitudCompra->{$campoAutoriza} = 1;
                $autorizacionesBase = $solicitudCompra->auto_admin == 1 && $solicitudCompra->auto_gg == 1;

                if (($autorizacionesBase && $solicitudCompra->tipo != 2) || ($autorizacionesBase && $solicitudCompra->tipo == 2 && $solicitudCompra->auto_macro == 1)) {
                    $solicitudCompra->estatus = EstatusSolicitud::EN_ORDEN_COMPRA;
                }

                $solicitudCompra->save();
            }
        });

        return response()->json([
            'status'  => 'success',
            'message' => 'Autorización registrada correctamente',
            'data'    => []
        ]);
    }
}
