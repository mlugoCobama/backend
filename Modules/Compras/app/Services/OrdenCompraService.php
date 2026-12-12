<?php

namespace Modules\Compras\Services;

use App\Enums\EstatusOrdenCompra;
use App\Enums\EstatusSolicitud;
use App\Helpers\NotificationHelper;
use App\Mail\SolicitudSurtido;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Compras\Http\Controllers\OrdenCompraPdfController;
use Modules\Compras\Models\Cotizaciones;
use Modules\Compras\Models\CotizacionesProveedores;
use Modules\Compras\Models\DatosVehiculo;
use Modules\Compras\Models\DetallesCotizacion;
use Modules\Compras\Models\DetalleSolicitud;
use Modules\Compras\Models\OrdenCompra;
use Modules\Compras\Models\ProveedorContacto;
use Modules\Compras\Models\Proveedores;
use Modules\Compras\Models\SolicitudesCompra;
use Modules\Compras\Transformers\DetallesCotizacionResource;
use Modules\Compras\Transformers\DetalleSolicitudCompraResource;
use Modules\Compras\Transformers\UsersResource;

class OrdenCompraService{

    /**
     * Servicio para la transición y sincronización de estatus.
     *
     * @var CambioEstatusService
     */
    protected $statusService;

    public function __construct(
        CambioEstatusService $statusService
    ) {
        $this->statusService = $statusService;
    }

    /**
     * Genera  un folio de orden de compra
     */
    public function generarFolio()
    {
        $ultimaOrden = OrdenCompra::orderBy('id', 'desc')->first();
            if ($ultimaOrden) {
                $ultimoFolio = $ultimaOrden->folio_oc;
                $numero = intval(substr($ultimoFolio, 3)) + 1;
            } else {
                $numero = 1;
            }
        $nuevoFolio = 'OC-' . str_pad($numero, 5, '0', STR_PAD_LEFT);

        return $nuevoFolio;
    }

    /**
     * Recupera una orden de compra en base a un id de cotizacion
     */
    public function consultarOrdenCompraByCotizacion($idCotizacion){
        return OrdenCompra::where('cotizaciones_id', $idCotizacion)->first();
    }

    /**
     * Genera un nuevo registro de orden de compra
     */
    public function storeOrden($data){
        $ordenCompra = new OrdenCompra();
        $ordenCompra->folio_oc = $this->generarFolio();
        $ordenCompra->fecha = now();
        $ordenCompra->entrega = $data["entrega"];
        $ordenCompra->modo_pago = $data["modoPago"];
        $ordenCompra->observaciones = $data["observaciones"];
        $ordenCompra->cotizaciones_id = $data["cotizaciones_id"];
        $ordenCompra->fecha_entrega = $data["fechaEntrega"];
        $ordenCompra->total_orden = $this->calcularTotalOrden($data['id_cotizacion_prov'] ?? $data['idCotProv']) ?? null;
        $ordenCompra->save();

        return $ordenCompra;
    }


    /**
     * Actualiza una orden de compra en abse a un modelo generado anteriormente
     */
    public function actualizarOrdenCompra($ordenCompra, $data)
    {
        $ordenCompra->observaciones = $data["observaciones"];
        $ordenCompra->entrega = $data["entrega"];
        $ordenCompra->modo_pago = $data["modoPago"];
        $ordenCompra->fecha_entrega = $data["fechaEntrega"];
        $ordenCompra->total_orden = $this->calcularTotalOrden($data['id_cotizacion_prov'] ?? $data['idCotProv']) ?? null;
        $ordenCompra->save();

        return $ordenCompra;
    }

    /**
     * Consulta para mostrar una orden de compra con sus detalles
     */
    public function getDataOrdenCompra( $idSolicitudCompra ){
        $solicitudCompra = SolicitudesCompra::where('id', $idSolicitudCompra)->first();
        if($solicitudCompra->tipo == 2){
            $user = UsersResource::collection(DB::connection('dashboard')->select("call SP_GetDataAutotanque(?,?)", [$solicitudCompra->usuario_destino, $solicitudCompra->empresa ]));
        }else{
            $user = UsersResource::collection(DB::connection('intranet')->select('call SOPORTEZM.SP_GetUsuarioId(?)', [$solicitudCompra->usuario_destino]));
        }

        $userSolicita = DB::connection('intranet')->select('call SOPORTEZM.SP_GetUsuarioId(?)', [$solicitudCompra->usuario_solicita]);

        $cotizacion = Cotizaciones::where('solicitudes_compra_id', $idSolicitudCompra)->first();

        $ordenCompra = OrdenCompra::where('cotizaciones_id', $cotizacion->id)->first();

        $cotizacionProveedor = CotizacionesProveedores::where('cotizaciones_id', $cotizacion->id)->Seleccionado()->first();

        $proveedor = Proveedores::where('id', $cotizacionProveedor->proveedores_id)->with(['datosPago'])->first();

        $detalleCotizacion = DetallesCotizacion::whereHas('detalleConfirmado')->with(['detalleConfirmado.unidadMedida'])->where('cotizaciones_proveedores_proveedores_id', $cotizacionProveedor->id)->get();

        $data =  [
            'ordenCompra' => $ordenCompra,
            'cotizacion' => $cotizacion,
            'cotizacionProveedor' => $cotizacionProveedor,
            'proveedor' => $proveedor,
            'detallesCotizacion' => $detalleCotizacion,
            'solicitudCompra' => $solicitudCompra,
            'destino' => $user,
            'solicita' => $userSolicita
        ];

        //Llamada a la funcion que genera el formato
            $pdf = new OrdenCompraPdfController();
            $file = $pdf->OrdenCompraFormatoInterno($data);

            // return $file;
            return [
                'folioOrdenCompra' => $ordenCompra->folio_oc,
                'folioSolicitudCompra' => $solicitudCompra->folio,
                'archivoPDF' => $file
            ];
    }

    /**
     * Envía un correo de solicitud de surtido
     */
    public function enviarCorreoSurtido($idOrdenCompra, $rutaComPago = null){

        $ordenCompra =  OrdenCompra::where('id',  $idOrdenCompra )->first();

        $cotizacion = Cotizaciones::where('id',  $ordenCompra->cotizaciones_id)->first();

        if(!$cotizacion){
            throw new \Exception('No se encontro la cotizacion asociada');
        }

        $proveedorSeleccionado = CotizacionesProveedores::where('cotizaciones_id', $cotizacion->id)
                     ->Seleccionado()->with(['datos_proveedor' => function ($query) {
                        $query->select('id', 'nombre', 'correo');
                }])->first(['id', 'proveedores_id', 'seleccionado', 'contacto_id']);

        if(!$proveedorSeleccionado){
                    throw new \Exception('No hay un proveedor seleccionado para esta cotizacion');
        }

                // Recupero los detalles de la cotizacion para el cuerpo del correo
        $detallesSC = DetalleSolicitudCompraResource::collection((DetalleSolicitud::with('DetalleAutotanque.DatosVehiculo')->confirmadas()->where('solicitudes_compra_id', $cotizacion->solicitudes_compra_id)->get()));
        $solicitudCompra = SolicitudesCompra::where('id',$cotizacion->solicitudes_compra_id )->first();
        $unidadDestino = $solicitudCompra->tipo == 2 ? DatosVehiculo::find($solicitudCompra->usuario_destino) : null;

        if($detallesSC->isEmpty()){
            throw new \Exception('No se encontraron detalles');
        }

                // Datos para el correo
        $datos = [
                'ordenCompra'=> $ordenCompra,
                'solicitudCompra' => $solicitudCompra,
                'cotizacion' => $cotizacion,
                'proveedor' => $proveedorSeleccionado,
                'detalles' => $detallesSC,
                'unidadDestino' => $unidadDestino
            ];

        $correoProveedor = $datos['proveedor']['datos_proveedor']['correo'];
        if(!empty($proveedorSeleccionado->contacto_id)){
            $contacto = ProveedorContacto::find($proveedorSeleccionado->contacto_id);
            if($contacto){
                $correoProveedor = $contacto->correo;
            }
        }


        // Notification::route('mail', $datos['proveedor']['datos_proveedor']['correo'])
        //                     ->notify(new SolicitudSurtido($datos));
        $pdfContenido = $this->getDataOrdenCompra($cotizacion->solicitudes_compra_id);

        Mail::to($correoProveedor)->send(new SolicitudSurtido($datos, $pdfContenido['archivoPDF'], $rutaComPago));
    }

    public function calcularTotalOrden($idCotProv)
    {
        $total = DetalleSolicitud::with([
            'DetallesCotizacion' => function ($query) use ($idCotProv) {
                $query->where('cotizaciones_proveedores_proveedores_id', $idCotProv);
            }
        ])
        ->where('confirmado', 1)
        ->get()
        ->sum(function ($detalle) {
            return $detalle->DetallesCotizacion->sum(function ($dc) use ($detalle) {
                return $dc->importe_unitario * $detalle->cantidad;
            });
        });

        // Aplicar IVA
        $totalConIva = $total * 1.16;

        return round($totalConIva, 4); // devolver con 4 decimales
    }




    public function actStatusOrdenSolicitud(int $idOrdenCompra, int $statusOrdenCompra, int $statusSolicitud, bool $esEntregaCompleta = false)
    {
        $orden = OrdenCompra::with(['documentos', 'cotizacion'])->find($idOrdenCompra);

        if (!$orden || !$orden->cotizacion) {
            return;
        }

        $solicitud = SolicitudesCompra::find($orden->cotizacion->solicitudes_compra_id);

        if (!$solicitud) {
            return;
        }

        // Valida si faltan facturas (true si el conteo de XML es 0)
        $faltanFacturas = $orden->documentos()
            ->whereNotNull('ruta_xml_factura')
            ->where('ruta_xml_factura', '!=', '')
            ->count() == 0;

        $estatusOrdenFinal = $statusOrdenCompra;
        $estatusSolicitudFinal = $statusSolicitud;


        if($statusOrdenCompra === EstatusOrdenCompra::PAGADA){
            $estatusOrdenFinal = EstatusOrdenCompra::PAGADA;
            $estatusSolicitudFinal = EstatusSolicitud::PAGADA;
        }else{

            //
            //
            // 1. COMPRAS A CRÉDITO
            // Regla: Se surte primero -> después se factura -> despues se paga -> port ultimo se carga complemento.
            // No se puede autorizar a pago si no es una entrega completa o faltan facturas
            // Si no es una entrega completa o faltan facturas se mantiene en surtido
            // No se finaliza hasta que está pagada, entregada y facturada.
            //
            if ($orden->modo_pago == 2) {
                if($esEntregaCompleta && !$faltanFacturas && $orden->pagado == 1){
                    $estatusOrdenFinal = EstatusOrdenCompra::CARGA_COMPLEMENTO;
                    $estatusSolicitudFinal = EstatusSolicitud::CARGA_COMPLEMENTO;

                } elseif ($esEntregaCompleta && !$faltanFacturas) {
                    $estatusOrdenFinal = EstatusOrdenCompra::AUTORIZADO_A_PAGO;
                    $estatusSolicitudFinal = EstatusSolicitud::AUTORIZADO_A_PAGO;
                } else {
                    // Si falta algo, se mantiene en surtido o proceso pendiente
                    $estatusOrdenFinal = EstatusOrdenCompra::EN_SURTIDO;
                    $estatusSolicitudFinal = EstatusSolicitud::EN_SURTIDO;
                }
            }
            //
            // 2. COMPRAS DE CONTADO
            // Regla: Se paga primero -> después se entrega -> por último se verifica factura.
            // Regla: Si se factura y aun no se paga se mantiene en Solicitado a Pago
            // No se finaliza hasta que está pagada, entregada y facturada.
            //
            else {
                // Esta pagada, es entrega completa y no faltan facturas
                if ($orden->pagado == 1 && $esEntregaCompleta && !$faltanFacturas) {
                    $estatusOrdenFinal = EstatusOrdenCompra::FINALIZADA;
                    $estatusSolicitudFinal = EstatusSolicitud::FINALIZADA;

                // No esta pagada, y no faltan facturas
                } elseif($orden->pagado != 1 && !$faltanFacturas){
                    $estatusOrdenFinal = EstatusOrdenCompra::SOLICITADO_PAGO;
                    $estatusSolicitudFinal = EstatusSolicitud::SOLICITADO_PAGO;
                }
                else {
                    // Si aún no se paga, no se ha entregado o falta factura, se queda en surtido/proceso
                    $estatusOrdenFinal = EstatusOrdenCompra::EN_SURTIDO;
                    $estatusSolicitudFinal = EstatusSolicitud::EN_SURTIDO;
                }
            }
        }

        if ($statusOrdenCompra === EstatusOrdenCompra::EN_SURTIDO) {
                $orden->surtido_solcitado = 1;
        }

        if ($statusOrdenCompra === EstatusOrdenCompra::PAGADA) {
                $orden->pagado = 1;
        }

        // Guardar cambios en la Orden y la Solicitud
        $orden->estatus = $estatusOrdenFinal;
        $orden->save();

        $solicitud->estatus = $estatusSolicitudFinal;
        $solicitud->save();

        $labels = EstatusSolicitud::labels();
        $label = $labels[$estatusSolicitudFinal] ?? 'DESCONOCIDO';
        NotificationHelper::sendNotificationEstatusChange($solicitud->id, $label);
    }


        public function esEntregaCompleta(int $ordenCompraId): bool
        {
            $orden = OrdenCompra::with('cotizacion')->find($ordenCompraId);

            if (!$orden || !$orden->cotizacion) {
                return false;
            }

            $solicitudId = $orden->cotizacion->solicitudes_compra_id;

            $detalles = DetalleSolicitud::where('solicitudes_compra_id',$solicitudId)
            ->with('almacenCompras')
            ->confirmadas()
            ->get();

            if ($detalles->isEmpty()) {
                return false;
            }

            return $detalles->every(function ($detalle) {
                $existencia = optional( $detalle->almacenCompras)->existencia ?? 0;
                return $existencia >= $detalle->cantidad;
            });
        }


        public function isSolicitudAutorizada($idSolicitud): bool
        {
            $solicitudCompra = SolicitudesCompra::find($idSolicitud);

            if (!$solicitudCompra) {
                return false;
            }

            $autorizacionBase = $solicitudCompra->auto_gg == 1 && $solicitudCompra->auto_admin == 1;

            if ($solicitudCompra->tipo == 2) {
                return $autorizacionBase && $solicitudCompra->auto_macro == 1;
            }

            return $autorizacionBase;
        }


        public function autorizarOrdenCompra($idOrdenCompra){
            $orden = OrdenCompra::find($idOrdenCompra);
                // Evento de autorizacion

            if($orden->modo_pago == 1){
                // Si es de  contado solicitar pago
                $this->statusService->actStatusOrdenSolicitud( $orden->id, EstatusOrdenCompra::SOLICITADO_PAGO , EstatusSolicitud::SOLICITADO_PAGO);
            }else{
                // Si es a credito se mueve a surtido
                $this->statusService->actStatusOrdenSolicitud($orden->id, EstatusOrdenCompra::EN_SURTIDO, EstatusSolicitud::EN_SURTIDO);
                $this->enviarCorreoSurtido($orden->id);
            }

        }



}
