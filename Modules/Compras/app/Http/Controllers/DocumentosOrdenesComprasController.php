<?php

namespace Modules\Compras\Http\Controllers;

use App\Http\Controllers\Controller;
// use App\Models\Complementos;
use Modules\Compras\Http\Requests\UploadDocsOCRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
//Model
use Modules\Compras\Models\DocumentosOrdenesCompra;

use App\Enums\EstatusOrdenCompra;
use App\Enums\EstatusSolicitud;
use App\Helpers\NotificationHelper;
use App\Mail\PagoOrdenCompra;
use Modules\Compras\Services\CfdiService;
//Utilities
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Modules\Compras\Http\Requests\SubirDocumentoRequest;
use Modules\Compras\Models\Cotizaciones;
use Modules\Compras\Models\CotizacionesProveedores;
use Modules\Compras\Models\DocumentosFactura;
use Modules\Compras\Models\OrdenCompra;
use Modules\Compras\Models\ProveedorContacto;
use Modules\Compras\Models\SolicitudesCompra;
use Modules\Compras\Services\OrdenCompraService;
use Modules\Compras\Services\PagosCorteService;
use ZipArchive;

/**
 * Class DocumentosOrdenesComprasController
 *
 * Controlador para la recepción, almacenamiento, parseo fiscal y consulta de documentos
 * relacionados a Órdenes de Compra (Facturas XML/PDF, Complementos de Pago REP y Comprobantes de dispersión).
 * Integra la extracción de atributos SAT CFDI 3.3/4.0 y la descarga empaquetada en ZIP.
 *
 * @package Modules\Compras\Http\Controllers
 */
class DocumentosOrdenesComprasController extends Controller
{

    private $documentos = ['factura_xml', 'factura_pdf', 'comprobante_pago', 'complemento_pago_xml', 'complemento_pago_pdf'];
    private $keys = ['ruta_xml_factura', 'ruta_pdf_factura', 'comprobante_pago', 'complemento_pago_xml', 'complemento_pago_pdf'];
    private $mContado = 1;
    private $mCredito = 2;

    /**
     * Constructor con inyección del servicio de parseo CFDI y de orden de compra.
     *
     * @param CfdiService $cfdiService
     * @param OrdenCompraService $ordenCompraService
     */
    public function __construct(
        protected CfdiService $cfdiService,
        protected OrdenCompraService $ordenCompraService,
        protected PagosCorteService $pagosCorteService
    ) {}

    /**
     * Almacena los archivos de orden compra
     */
    public function store(UploadDocsOCRequest $request)
    {
        try {
            $data = $request;
            $hoy = date("jnY");
            $time = time();

            $docsOrdenCompra = new DocumentosOrdenesCompra();

            $carpetaOrdenCompra = 'docsOrdenCompra/' . $data['orden_compra_id'];
            Storage::makeDirectory($carpetaOrdenCompra);
            for ($i = 0; $i < count($this->documentos); $i++) {

                if ($data->hasFile($this->documentos[$i])) {
                    $nombreArchivo = $this->documentos[$i] . $hoy . $time . "." . $data->file($this->documentos[$i])->getClientOriginalExtension();
                    $docsOrdenCompra->{$this->keys[$i]} = $data->file($this->documentos[$i])->storeAs($carpetaOrdenCompra, $nombreArchivo);
                }
            }

            $docsOrdenCompra->orden_compra_id = $data["orden_compra_id"];
            $docsOrdenCompra->fecha = date('Y-m-d H:i:s');
            $docsOrdenCompra->save();

            $orden = OrdenCompra::find($data["orden_compra_id"]);
            if($orden){
                if($data->hasFile('comprobante_pago')){
                    $this->eventosComprobantePago($orden->id, $orden, $docsOrdenCompra->comprobante_pago);
                }
                if($data->hasFile('factura_xml')){
                    $this->eventosFacturaXml($orden->id, $orden);
                    $factura = $this->cfdiService->parsear($request->file('factura_xml'));

                    $docsOrdenCompra->serie = $factura['serie'] ?? null;
                    $docsOrdenCompra->folio = $factura['folio'] ?? null;
                    $docsOrdenCompra->subtotal = $factura['subtotal'] ?? null;
                    $docsOrdenCompra->total = $factura['total'] ?? null;
                    $docsOrdenCompra->emisor_rfc = $factura['emisor_rfc'] ?? null;
                    $docsOrdenCompra->fecha_factura = $factura['fecha'] ?? null;
                    $docsOrdenCompra->uuid = $factura['uuid'] ?? '';
                    $docsOrdenCompra->save();

                    $this->pagosCorteService->vincularFacturaAObligacion($orden, $docsOrdenCompra);

                    $conceptosFacturaCargada = $this->cfdiService->extraerConceptosUploadFile($request->file('factura_xml'));
                    $conceptosFacturados = $this->cfdiService->isEntregaTotal($orden->cotizacion->solicitudes_compra_id, $conceptosFacturaCargada) ?? false;

                    $facturadoTotal = $this->validarFacturadoTotalCompra($data['total_compra'], $factura['total'], $data['suma_facturas']);
                    if(!$facturadoTotal){
                         $orden->pagado = 2;
                         $orden->save();
                    }
                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Se ha guardado correctamente',
                'data' => [],
                'facturadoTotalmente' => $conceptosFacturados ?? false,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Ocurrió un error al guardar los documentos',
                'error' => $e->getMessage()
            ]);
        }



        // return $carpetaOrdenCompra;
    }
    /**
     * Recupera los documentos de orden de compra
     * en base al id de orden de compra
     */
    public function show($id)
    {
        // $registro = DocumentosOrdenesCompra::where('orden_compra_id', $id)->get();
        // $rutas = DocumentosOrdenesCompra::where('orden_compra_id', $id)->get(['id', 'fecha', 'ruta_xml_factura as xml', 'ruta_pdf_factura as representacion_impresa']);
        $rutas = $this->queryComprobantes($id);
        $rutaIds = $rutas->pluck('id')->toArray();
        $docsFactura = DocumentosFactura::whereIn('com_documentos_ordenes_compra_id', $rutaIds)->get(['id', 'fecha', 'tipo_documento', 'xml', 'representacion_impresa']);
        $registros = $rutas->concat($docsFactura);
        return $registros;
    }


    /**
     * Guarda los documentos de orden de compra
     * Facturas XML, Facturas PDF, Comprobantes de pago
     */
    public function update(UploadDocsOCRequest $request, $id)
    {
        $docsOrdenCompra = DocumentosOrdenesCompra::where('id', $id)->first();
        if (!$docsOrdenCompra) {
            return response()->json([
                'status' => 'error',
                'message' => 'Error de validación',
                'error' => 'El registro al que se intenta acceder no existe'
            ]);
        }

        try {
            $data = $request;
            $hoy = date("jnY"); //Recuperar la fecha del dia de hoy para diferenciar el registro nuevo
            $time = time(); //Marca temporal del momento en el que se subió

            $carpetaOrdenCompra = 'docsOrdenCompra/' . $data['orden_compra_id'];
            Storage::makeDirectory($carpetaOrdenCompra);
            for ($i = 0; $i < count($this->documentos); $i++) {
                if ($data->hasFile($this->documentos[$i])) {

                    $archivoEliminar = $docsOrdenCompra->{$this->keys[$i]}; //Recupera el anterior ruta del archivo al a eliminar
                    if ($archivoEliminar) {
                        Storage::delete($archivoEliminar);
                    }
                    $nombreArchivo = $this->documentos[$i] . $hoy . $time . "." . $data->file($this->documentos[$i])->getClientOriginalExtension(); //Asigna un nuevo nombre al archivo
                    $docsOrdenCompra->{$this->keys[$i]} = $data->file($this->documentos[$i])->storeAs($carpetaOrdenCompra, $nombreArchivo); //Actualiza la ruta y el archivo
                }
            }
            $docsOrdenCompra->save();

            $orden = OrdenCompra::find($data["orden_compra_id"]);
            if($orden){
                $mPago = $orden->modo_pago;
                if($data->hasFile('comprobante_pago')){
                    $this->eventosComprobantePago($orden->id, $orden, $docsOrdenCompra->comprobante_pago);
                }
                if($data->hasFile('factura_xml')){
                    $this->eventosFacturaXml($orden->id, $orden);
                    $factura = $this->cfdiService->parsear($request->file('factura_xml'));

                    $docsOrdenCompra->serie = $factura['serie'] ?? null;
                    $docsOrdenCompra->folio = $factura['folio'] ?? null;
                    $docsOrdenCompra->subtotal = $factura['subtotal'] ?? null;
                    $docsOrdenCompra->total = $factura['total'] ?? null;
                    $docsOrdenCompra->emisor_rfc = $factura['emisor_rfc'] ?? null;
                    $docsOrdenCompra->fecha_factura = $factura['fecha'] ?? null;
                    $docsOrdenCompra->uuid = $factura['uuid'] ?? '';
                    $docsOrdenCompra->save();

                    $this->pagosCorteService->vincularFacturaAObligacion($orden, $docsOrdenCompra);

                    $conceptosFacturaCargada = $this->cfdiService->extraerConceptosUploadFile($request->file('factura_xml'));
                    $conceptosFacturados = $this->cfdiService->isEntregaTotal($orden->cotizacion->solicitudes_compra_id, $conceptosFacturaCargada) ?? false;

                    $facturadoTotal = $this->validarFacturadoTotalCompra($data['total_compra'], $factura['total'], $data['suma_facturas']);
                    if(!$facturadoTotal){
                         $orden->pagado = 2;
                         $orden->save();
                    }

                }
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Se ha actualizado correctamente',
                'data' => $docsOrdenCompra,
                'facturadoTotalmente' => $conceptosFacturados ?? false,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Ocurrio un error al guardar el archivo',
                'error' => $e->getMessage()
            ]);
        }
    }

    public function destroy($id)
    {
        //
    }

    /**
     * Lee y procesa las facturas y comprobantes XML asociados a la orden de compra,
     * extrayendo catálogos SAT, UUIDs, conceptos, impuestos y montos desagregados.
     *
     * @param  int  $id  ID de la orden de compra.
     */
    public function leerYProcesarXML($id)
    {
        $documentos = $this->queryComprobantes($id);

        $rutas = json_decode(json_encode($documentos), true);

        $rutaIds = $documentos->pluck('id')->toArray();

        $docsFactura = DocumentosFactura::whereIn('com_documentos_ordenes_compra_id', $rutaIds)->get(['id', 'fecha', 'tipo_documento', 'xml', 'representacion_impresa']);

        $factura = $this->leerComprobante($rutas, 'xml');

        // $uuidOriginal = $factura['comprobantes'][0]['UUID'];
        $uuidOriginal = $factura['UUIDs'];

        $docsFacturaProcesados = $this->leerComprobante($docsFactura, 'xml', $uuidOriginal);

        // Fusionar comprobantes
        $comprobantesFactura = $factura['comprobantes'];
        $comprobantesDocs = $docsFacturaProcesados['comprobantes'] ?? [];

        $uuidFactura = $factura['UUIDs'];
        $uuidsDocs = $docsFacturaProcesados['UUIDs'] ?? [];

        $factura['comprobantes'] = array_merge($comprobantesFactura, $comprobantesDocs);
        $factura['UUIDs'] = array_merge($uuidFactura, $uuidsDocs);
        return response()->json([
            'factura' => $factura,
        ], 200);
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
        $path = storage_path("app/docsOrdenCompra/{$id}/{$fileName}");
        if (!File::exists($path)) {
            abort(404);
        }
        return response()->file($path);
    }


    /**
     * Genera un archivo ZIP que contiene las facturas en formato PDF y XML de una orden de compra específica.
     *
     * @param int $id ID de la orden de compra.
     */
    public function downloadFacturas($id)
    {

        $rutas = DocumentosOrdenesCompra::where('orden_compra_id', $id)->get(['id', 'fecha', 'ruta_xml_factura as xml', 'ruta_pdf_factura as representacion_impresa']);
        $rutaIds = $rutas->pluck('id')->toArray();
        $docsFactura = DocumentosFactura::whereIn('com_documentos_ordenes_compra_id', $rutaIds)->get(['id', 'fecha', 'tipo_documento', 'xml', 'representacion_impresa']);

        $docs = $rutas->concat($docsFactura);


        $zip = new ZipArchive();
        $zipFileName = 'facturas_' . $id . '.zip';
        $zipPath = storage_path('app/' . $zipFileName);

        if ($zip->open($zipPath, ZipArchive::CREATE) === TRUE) {
            foreach ($docs as $ruta) {
                $archivos = [
                    $ruta['xml'],
                    $ruta['representacion_impresa'],
                ];

                foreach ($archivos as $archivo) {
                    if (!is_null($archivo) && Storage::exists($archivo)) {
                        $zip->addFile(Storage::path($archivo), basename($archivo));
                    }
                }
            }
            $zip->close();
        } else {
            return response()->json([
                'status' => 'error',
                'message' => 'No se pudo generar el archivo ZIP'
            ], 500);
        }

        return response()->download($zipPath)->deleteFileAfterSend(true);
    }


    /**
     * Recupera los datos del XML y los procesa listos para mostrar en el backend.
     *
     * @param array $rutas Datos que se obtienen de la consulta.
     * @param string $key Campo del cual se obtiene la ruta.
     * @param array $id UUIDs de las facturas cargadas.
     *
     * @return array Datos procesados listos para mostrar.
     */
    public function leerComprobante($rutas, $key, $id = null)
    {
        // Carga de catálogos SAT
        $assetsJson = 'Modules/Compras/resources/assets/json';
        $catMP = File::get(base_path("$assetsJson/catalogoSAT/metodoPago.json"));
        $catRF = File::get(base_path("$assetsJson/catalogoSAT/regimenFiscal.json"));
        $catUC = File::get(base_path("$assetsJson/catalogoSAT/usoCFDI.json"));
        $catTC = File::get(base_path("$assetsJson/catalogoSAT/tipoComprobante.json"));

        $jsonMP = json_decode($catMP, true);
        $jsonRF = json_decode($catRF, true);
        $jsonUCfdi = json_decode($catUC, true);
        $jsonTC = json_decode($catTC, true);

        // Inicializar estructura de respuesta
        $factura = [
            'comprobantes'    => [],
            // 'complementos'    => [],
            'impuestos'       => [],
            'emisor'          => [],
            'receptor'        => [],
            'metodoPago'      => [],
            'sumaSubTotal'    => 0,
            'sumaTotal'       => 0,
            'UUIDs'           => [],
        ];

        $nsCfdi = 'http://www.sat.gob.mx/cfd/4';
        $nsTfd  = 'http://www.sat.gob.mx/TimbreFiscalDigital';
        $nsPago = 'http://www.sat.gob.mx/Pagos20';


        foreach ($rutas as $index => $ruta) {
            // Valida que la tenga un archivo xml que pueda leer
            if ($ruta[$key] != null && !empty($ruta[$key])) {
                $rutaXML = storage_path('app/' . $ruta[$key]);
                // if (!file_exists($rutaXML)) {
                //     return response()->json([
                //         'message' => 'Archivo no encontrado: ' . $ruta[$key]
                //     ], 404);
                // }
                if (file_exists($rutaXML)){
                    $contenidoXML = file_get_contents($rutaXML);
                    $xml = new \SimpleXMLElement($contenidoXML);

                    //  Registrar namespaces antes de cualquier xpath()
                    $xml->registerXPathNamespace('cfdi', $nsCfdi);
                    $xml->registerXPathNamespace('tfd', $nsTfd);
                    $xml->registerXPathNamespace('pago20', $nsPago);

                    // Timbre fiscal
                    $timbres = $xml->xpath('//cfdi:Complemento/tfd:TimbreFiscalDigital');
                    $uuid = null;

                    if (!empty($timbres)) {
                        $uuid = (string) $timbres[0]['UUID'];
                        $factura['UUIDs'][] = (string) $timbres[0]['UUID'];
                    }

                    // Datos comprobante principal
                    $comprobante = $xml->xpath('//cfdi:Comprobante')[0] ?? null;
                    if ($comprobante) {
                        $fecha    = (string) $comprobante['Fecha'];
                        $folio = (string) $comprobante['Folio'];
                        $subtotal = (float) $comprobante['SubTotal'];
                        $total    = (float) $comprobante['Total'];
                        $tipoComprobante = (string) $comprobante['TipoDeComprobante'];
                        $formaPago = (string) $comprobante['FormaPago'];
                        $serie = (string) $comprobante['Serie'];


                        $factura['comprobantes'][] = [
                            'idRuta'           => $ruta['id'] ?? null,
                            'fecha'            => $fecha,
                            'folio'            => $folio,
                            'serie'            => $serie,
                            'formaPago'        => $formaPago,
                            'subTotal'         => $tipoComprobante === 'E' ? $subtotal * -1 : $subtotal,
                            'tComprobante'     => (string) $comprobante['TipoDeComprobante'],
                            'tComprobanteDesc' => strtoupper($jsonTC[(string) $comprobante['TipoDeComprobante']]['descripcion']) ?? null,
                            'moneda'           => (string) $comprobante['Moneda'],
                            'total'            => $tipoComprobante === 'E' ? $total * -1 : $total,
                            'UUID'             => (string) $uuid ??  null,
                            'xml'                   => $ruta['xml'] ?? null,
                            'representacion_impresa' => $ruta['representacion_impresa'] ?? null,
                        ];

                        // $factura['sumaSubTotal'] += (float) $subtotal;
                        // $factura['sumaTotal']    += (float) $total;

                        $factura['sumaSubTotal'] += $tipoComprobante === 'E' ? $subtotal * -1 : $subtotal;
                        $factura['sumaTotal']    += $tipoComprobante === 'E' ? $total * -1 : $total;

                        if($index === 0){
                            $factura['metodoPago'] = [
                            'metodoPago'     => (string) $comprobante['MetodoPago'] ?? null,
                            'metodoPagoDesc' => $jsonMP[(string) $comprobante['MetodoPago']]['descripcion'] ?? null,
                            ];
                        }


                    }

                    // Datos de complementos de pagos
                    $complementos = $xml->xpath('//cfdi:Complemento/pago20:Pagos/pago20:Pago');
                    if (!empty($complementos)) {
                        foreach ($complementos as $complemento) {
                            // Registrar en el contexto de este nodo antes de xpath si se requiere
                            $complemento->registerXPathNamespace('pago20', $nsPago);

                            $fechaPago   = (string) $complemento['FechaPago'];
                            $monedaPago  = (string) $complemento['MonedaP'];
                            $formaPagoP  = (string) $complemento['FormaDePagoP'];

                            foreach ($complemento->xpath('pago20:DoctoRelacionado') as $doc) {
                                $serie           = (string) $doc['Serie'];
                                $folio           = (string) $doc['Folio'];
                                $numParcialidad  = (string) $doc['NumParcialidad'];
                                $impSaldoAnt     = (float) $doc['ImpSaldoAnt'];
                                $impPagado       = (float) $doc['ImpPagado'];
                                $uuid            = (string) $doc['IdDocumento'] ?: (string) $doc['UUID'] ?? null;

                                // if ($uuid === $id) {
                                if (is_array($id) && in_array($uuid, $id)) {
                                    $factura['comprobantes'][] = [
                                        'idRuta'                => $ruta['id'] ?? null,
                                        'fecha'                 => $fechaPago,
                                        'folio'                 => $folio ?? "-",
                                        'serie'                 => $serie ?? "-",
                                        'subTotal'              => $impPagado ?? "-",
                                        'formaPago'             => $formaPagoP ?? "-",
                                        'tComprobante'          => (string) $comprobante['TipoDeComprobante'],
                                        'tComprobanteDesc'      => strtoupper($jsonTC[(string) $comprobante['TipoDeComprobante']]['descripcion'] . '-parc ' . $numParcialidad) ?? null,
                                        'moneda'                => $monedaPago ?? "-",
                                        'total'                 => $impSaldoAnt ?? "-",
                                        'UUID'                  => $uuid,
                                        'xml'                   => $ruta['xml'] ?? null,
                                        'representacion_impresa' => $ruta['representacion_impresa'] ?? null,
                                    ];
                                }
                            }
                        }
                    }

                    // Impuestos
                    $impuestos = $xml->xpath('//cfdi:Impuestos') ?? [];
                    foreach ($impuestos as $impuesto) {
                        if (isset($impuesto['TotalImpuestosTrasladados'])) {
                            $factura['impuestos'][] = (float) $impuesto['TotalImpuestosTrasladados'];
                        }
                    }

                    // Datos emisor
                    $emisor = $xml->xpath('//cfdi:Emisor')[0] ?? null;
                    if ($emisor) {
                        $factura['emisor'] = [
                            'rfc'              => (string) $emisor['Rfc'],
                            'nombre'           => (string) $emisor['Nombre'],
                            'regimenFiscal'    => (string) $emisor['RegimenFiscal'],
                            'regimenFiscalDesc' => $jsonRF[(string) $emisor['RegimenFiscal']]['descripcion'] ?? null,
                        ];
                    }

                    // Datos receptor
                    $receptor = $xml->xpath('//cfdi:Receptor')[0] ?? null;
                    if ($receptor) {
                        $factura['receptor'] = [
                            'rfc'                    => (string) $receptor['Rfc'],
                            'nombre'                 => (string) $receptor['Nombre'],
                            'usoCFDI'                => (string) $receptor['UsoCFDI'],
                            'usoCFDIDesc'            => $jsonUCfdi[(string) $receptor['UsoCFDI']]['descripcion'] ?? null,
                            'domicilioFiscalReceptor' => (string) $receptor['DomicilioFiscalReceptor'] ?? null,
                        ];
                    }
                }
            } else {
                //Respuesta en el caso que no tenga un XML
                if( $ruta['tipo_documento'] == 'comprobante_pago'){
                    $factura['comprobantes'][] = [
                        'idRuta'                 => $ruta['id'] ?? null,
                        'fecha'                  => $ruta['fecha'],
                        'folio'                  => " - ",
                        'serie'                  => " - ",
                        'subTotal'               => 0,
                        'formaPago'              => " - ",
                        'tComprobante'           => " - ",
                        'tComprobanteDesc'       => (string) strtoupper(str_replace("_", " ", $ruta['tipo_documento'])),
                        'moneda'                 => " - ",
                        'total'                  => 0,
                        'UUID'                   => " - ",
                        'xml'                    => $ruta['xml'] ?? null,
                        'representacion_impresa' => $ruta['representacion_impresa'] ?? null,
                    ];
                }

            }
        }
        return $factura;
    }

    /**
    * Descarga un archivo directamente del servidor
    * @param string $folder -> nombre del folder del tipo de documento en el storage ej: docsOrdenCompra
    * @param int $id -> id con el que se nombra la subcarpeta ej:  id_orden_compra: 2
    * @param int $file -> archivo junto con su extension: factura_xml9820251754754870.xml
    */
    public function downloadXML($folder, $id, $file)
    {
        $filePath = storage_path("app/$folder/$id/$file");

        $fileName = "$file";
        if (!File::exists($filePath)) {
            return response()->json([
                'error' => 'Archivo no encontrado',
            ], 404);
        }

        $type = File::mimeType($filePath);
        return response()->streamDownload(function () use ($filePath) {
            echo File::get($filePath);
        }, $fileName, [
            'Content-Type' => $type,
        ]);
    }


    /**
     * Sube y guarda documentos relacionados con una factura.
     *
     * @param Request $request -> debe contener:
     *  'orden_compra_id': int, 'tipo_documento': string, 'archivo_xml': file, 'archivo': file, 'idFactura': int
     */
    public function subirDocumento(SubirDocumentoRequest $request)
    {
        $data = $request->validated();
        $hoy = date("jnY"); //Recuperar la fecha del dia de hoy para diferenciar el registro nuevo
        $time = time(); //Marca temporal del momento en el que se subió
        $sufijo = $hoy . $time;
        $carpetaOrdenCompra = 'docsOrdenCompra/' . $data['orden_compra_id'];
        Storage::makeDirectory($carpetaOrdenCompra);

        $docsFactura = new DocumentosFactura();
        $docsFactura->tipo_documento = $data['tipo_documento'];


        foreach (['archivo_xml' => 'xml', 'archivo' => 'representacion_impresa'] as $campo => $columna) {
            if ($request->hasFile($campo)) {
                $ext            = $request->file($campo)->getClientOriginalExtension();
                $nombre         = "{$data['tipo_documento']}{$sufijo}.{$ext}";
                $docsFactura->$columna  = $request->file($campo)->storeAs($carpetaOrdenCompra, $nombre);
            }
        }

        $docsFactura->com_documentos_ordenes_compra_id = $data['idFactura'];
        $docsFactura->fecha = date('Y-m-d H:i:s') ?? now();
        $docsFactura->save();

        //Si se sube un complemento de pago
        if($data['tipo_documento'] ==  'complemento_pago'){
            //Mover a estatus carga complemento
             $this->actStatusOrdenSolicitud($data['orden_compra_id'], EstatusOrdenCompra::CARGA_COMPLEMENTO, EstatusSolicitud::CARGA_COMPLEMENTO);
        }

        // Si se sube un comprobante de pago
         if($data['tipo_documento'] ==  'comprobante_pago'){
             $orden = OrdenCompra::find($data["orden_compra_id"]);

             $this->eventosComprobantePago($data["orden_compra_id"], $orden, $docsFactura->representacion_impresa);
         }

        return response()->json([
            'status' => 'success',
            'message' => 'Documento guardado correctamente',
            'data' => []
        ]);
    }

    public function actStatusOrdenSolicitud($idOrdenCompra, $statusOrdenCompra, $estatusSolicitud){

        $orden = OrdenCompra::where('id', $idOrdenCompra)->first();
        if ($orden) {
            $orden->estatus = $statusOrdenCompra;
            if($statusOrdenCompra === EstatusOrdenCompra::EN_SURTIDO){
                $orden->surtido_solcitado = 1;
            }
            if($statusOrdenCompra === EstatusOrdenCompra::PAGADA){
                $orden->pagado = 1;
            }
            $orden->save();
        }
        $cotizacion = Cotizaciones::where('id', $orden->cotizaciones_id)->first();

        $solicitud = SolicitudesCompra::find($cotizacion->solicitudes_compra_id);
        if ($solicitud) {
            $solicitud->estatus = $estatusSolicitud;
            $solicitud->save();
            $labels = EstatusSolicitud::labels();
            $label = $labels[$estatusSolicitud] ?? 'DESCONOCIDO';
            NotificationHelper::sendNotificationEstatusChange($solicitud->id, $label);
        }

    }


    public function enviarCorreoPago($ordenCompra, $rutaPago)
    {
        $cotizacion = Cotizaciones::find($ordenCompra->cotizaciones_id);
        if (!$cotizacion) {
            throw new \Exception('No se encontró la cotización asociada');
        }

        $proveedorSeleccionado = CotizacionesProveedores::where('cotizaciones_id', $cotizacion->id)
            ->Seleccionado()
            ->with(['datos_proveedor' => function ($query) {
                $query->select('id', 'nombre', 'correo');
            }])->first(['id', 'proveedores_id', 'seleccionado', 'contacto_id']);

        if (!$proveedorSeleccionado) {
            throw new \Exception('No hay un proveedor seleccionado para esta cotización');
        }

        $solicitudCompra = SolicitudesCompra::find($cotizacion->solicitudes_compra_id);
        if (!$solicitudCompra) {
            throw new \Exception('No se encontró la solicitud de compra');
        }

        $datos = [
            'ordenCompra' => $ordenCompra,
            'solicitudCompra' => $solicitudCompra,
            'cotizacion' => $cotizacion,
            'proveedor' => $proveedorSeleccionado,
        ];

        $correoProveedor = $proveedorSeleccionado->datos_proveedor->correo;
        if(!empty($proveedorSeleccionado->contacto_id)){
            $contacto = ProveedorContacto::find($proveedorSeleccionado->contacto_id);
            if($contacto){
                $correoProveedor = $contacto->correo;
            }
        }

        $pdfContenido = $this->ordenCompraService->getDataOrdenCompra($cotizacion->solicitudes_compra_id);
        Mail::to($correoProveedor)->send(new PagoOrdenCompra($datos, $rutaPago, $pdfContenido['archivoPDF']));
    }

    /**
     * Gestiona las transiciones de estatus automáticas cuando se carga un comprobante de pago.
     * En compras de contado avanza a EN_SURTIDO; en crédito solicita CARGA_COMPLEMENTO.
     *
     * @param  int  $idOrdenCompra  ID de la orden de compra.
     * @param  $orden  Instancia de la orden de compra.
     * @param  string  $rutaCompPago  Ruta física del comprobante subido.
     */
    private function eventosComprobantePago($idOrdenCompra, $orden, $rutaCompPago){
        // Flujo compra contado
        if($orden->modo_pago == $this->mContado){
            // Si se sube un comprobante de pago se marca como pagada
            $this->ordenCompraService->actStatusOrdenSolicitud($idOrdenCompra , EstatusOrdenCompra::PAGADA, EstatusSolicitud::PAGADA);
            // Una vez pagada se marca como en surtido
            $this->ordenCompraService->actStatusOrdenSolicitud($idOrdenCompra, EstatusOrdenCompra::EN_SURTIDO, EstatusSolicitud::EN_SURTIDO);
            // Se notifica el pago a proveedor
            $this->enviarCorreoPago($orden, $rutaCompPago);

        // Flujo Credito
        }else{
            $esEntregaCompleta = $this->ordenCompraService->esEntregaCompleta($idOrdenCompra) ?? false;
            // Si se sube un comprobante de pago se marca como pagada
            $this->ordenCompraService->actStatusOrdenSolicitud($idOrdenCompra, EstatusOrdenCompra::PAGADA, EstatusSolicitud::PAGADA);
            // Una vez pagada se solicita la carga del complemento de pago
            $this->ordenCompraService->actStatusOrdenSolicitud($idOrdenCompra, EstatusOrdenCompra::CARGA_COMPLEMENTO ,EstatusSolicitud::CARGA_COMPLEMENTO, $esEntregaCompleta);
            // Se notifica el pago a proveedor
            $this->enviarCorreoPago($orden, $rutaCompPago);
        }

    }

    /**
     * Reevalúa los estados de la orden y solicitud tras subir un archivo XML de factura.
     * Contado: Pagada + Entregada + Facturada -> FINALIZADA.
     * Crédito: Entregada + Facturada -> AUTORIZADO_A_PAGO.
     *
     * @param  int  $idOrdenCompra  ID de la orden de compra.
     * @param  $orden  Instancia de la orden de compra.
     * @return void
     */
    private function eventosFacturaXml($idOrdenCompra, $orden){
        // Obtenemos si la orden ya cuenta con entrega completa (ajusta el nombre del campo o método según tu BD)
        $esEntregaCompleta = $this->ordenCompraService->esEntregaCompleta($idOrdenCompra) ?? false;

        // Reevaluamos el estatus centralizado para que verifique si ya se cumplen:
        // Contado: Pagada + Entregada + Facturada -> Pasa a FINALIZADA
        // Crédito: Entregada + Facturada -> Pasa a AUTORIZADO_A_PAGO
        $this->ordenCompraService->actStatusOrdenSolicitud(
            $idOrdenCompra,
            $orden->estatus,
            $orden->cotizacion->solicitud->estatus ?? 0,
            $esEntregaCompleta
        );
    }

    /**
     * Consulta el conjunto unificado de facturas y comprobantes cargados a una orden de compra.
     *
     * @param  int  $idOrdenCompra  ID de la orden de compra.
     */
    public function queryComprobantes($idOrdenCompra){
        $rutasQuery = DB::table('com_documentos_ordenes_compra')
            ->select([
                'id',
                'fecha',
                DB::raw("'factura' as tipo_documento"),
                'ruta_pdf_factura as representacion_impresa',
                'ruta_xml_factura as xml'
            ])
            ->where('orden_compra_id', $idOrdenCompra)
            ->whereNotNull('ruta_pdf_factura')
            ->where('ruta_pdf_factura', '!=', '');

        // Segundo conjunto: comprobante
        $comprobanteQuery = DB::table('com_documentos_ordenes_compra')
            ->select([
                'id',
                'fecha',
                DB::raw("'comprobante_pago' as tipo_documento"),
                'comprobante_pago as representacion_impresa',
                DB::raw("'' as xml")
            ])
            ->where('orden_compra_id', $idOrdenCompra)
            ->whereNotNull('comprobante_pago')
            ->where('comprobante_pago', '!=', '');
        // Unión de ambas consultas
        return $rutasQuery->union($comprobanteQuery)->get();
    }

    /**
     * Valida si el acumulado de facturas cargadas cubre la totalidad del importe de la orden de compra.
     *
     * @param  float|int  $totalCompra  Monto total de la orden de compra.
     * @param  float|int  $totalFacturaEntrante  Total del XML de la factura que se está subiendo.
     * @param  float|int  $totalAcumuladoFacturas  Suma previa de facturas ya registradas.
     */
    private function validarFacturadoTotalCompra( $totalCompra, $totalFacturaEntrante, $totalAcumuladoFacturas = 0){
        $totalFacturado = $totalAcumuladoFacturas + $totalFacturaEntrante;
        return round($totalFacturado) >= round($totalCompra);
    }


}
