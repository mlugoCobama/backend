<?php

namespace Modules\Compras\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Modules\Compras\Models\EntregaTecnicos;
use Modules\Compras\Services\AlmacenProductosService;
use Modules\Compras\Services\AlmacenService;
use Modules\Compras\Services\HomologadorService;
use Modules\Compras\Transformers\AlmacenComprasResource;
use Modules\Compras\Transformers\MovimientoAlmacenResource;
use Modules\Compras\Transformers\SalidasResource;
use Modules\Macro\Models\Almacen;

/**
 * Class AlmacenComprasConrollerController
 *
 * Controlador para la gestión y consulta de inventario generado por compras (especialmente recursos tecnológicos y TI).
 * Administra las existencias disponibles por empresa, salidas a técnicos y homologación histórica de artículos.
 *
 */
class AlmacenComprasConrollerController extends Controller
{
    /**
     * Servicio general de almacén.
     *
     * @var AlmacenService
     */
    protected $almacenService;

    /**
     * Servicio de productos en almacén.
     *
     * @var AlmacenProductosService
     */
    protected $almacenProductos;

    /**
     * Constructor con inyección de servicios de almacén.
     *
     * @param AlmacenService $almacenService
     * @param AlmacenProductosService $almacenProductos
     */
    public function __construct(
        AlmacenService $almacenService,
        AlmacenProductosService $almacenProductos
    ){
        $this->almacenService = $almacenService;
        $this->almacenProductos = $almacenProductos;
    }

    /**
     * Rcupera los detalles de las compras de ti
     */
    public function index()
    {
        $query = DB::table('com_almacen as ca')
        ->join('com_detalle_solicitud as cds', 'ca.com_detalle_solicitud_id', '=', 'cds.id')
        ->join('com_cat_unidades_medida as ccum', 'ccum.id', '=', 'cds.cat_unidades_medida_id')
        ->join('com_solicitudes_compra as csc', 'csc.id', '=', 'cds.solicitudes_compra_id')
        ->join('com_catalogo_sistemas_auto as ccsa', 'ccsa.id', '=', 'csc.com_cat_sistemas_auto_id')
        ->where('cds.confirmado', 1)
        ->where('csc.tipo', 3)
        ->where('ca.existencia','>', 0)
        ->select([
            'ca.id',
            'csc.id as solicitud_id',
            'csc.folio',
            'csc.empresa',
            'csc.usuario_destino',
            'ca.fecha_actualizacion as fecha',
            'csc.com_cat_sistemas_auto_id',
            'ccsa.sistema as categoria',
            'cds.id as detalle_id',
            // 'cds.cantidad',
            'ca.existencia as cantidad',
            'ccum.nombre as unidad',
            'cds.descripcion',
            'cds.observaciones',
            'ccum.nombre as unidad',
            'cds.estatus_almacen'

        ])
        ->get();

            return response()->json([
                'status' => 'success',
                'message' => 'Compras de recursos tecnologico recuperadas correctamete',
                'data' => AlmacenComprasResource::collection($query),
            ]);
    }


    public function create()
    {
        return view('compras::create');
    }


    public function store(Request $request)
    {

        $data = $request->all();
        $tecnicoAsignado = $data['tecnico'];

        $movimientos = $data['materiales'];

        $user = $request->user();
        $userId = $user->id;
        try {
        DB::beginTransaction();
            $entrega =  $this->almacenService->storeEntregaTecnico( $userId ,$tecnicoAsignado);
            foreach ($movimientos as $movimiento) {
            $this->almacenService->storeMovimientoAlmacen($movimiento,$userId,$tecnicoAsignado, $entrega->id);
            $this->almacenService->actualizarExistencia($movimiento['id'], $movimiento['cantidad'], -1);
        }
        DB::commit();
        } catch (\Exception $e) {
        DB::rollBack();

        return response()->json([
            'message' => 'Error al generar movimientos',
            'error' => $e->getMessage(),
            'status' => 'error',
        ], 500);
    }

        return response()->json([
            'data' => $data,
            'message' => 'Movimientos generados correctamente',
            'status' => 'success',
        ]);
    }

    public function show($id)
    {
        $data =  $this->almacenService->getEntradasPendientes($id);
        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Entradas pendientes recuperadas correctamente'
        ]);
    }


    public function edit($id)
    {
        return view('compras::edit');
    }

    public function update(Request $request, $id): RedirectResponse
    {
        //
    }

    public function destroy($id)
    {
        //
    }

    public function altaAlmacem(){

    }

    public function calcularExistencia(){

    }

    public function actualizarExistencia(){

    }

    public function recuperarMovimientosSolicitud(){

    }

    public function recuperarAlmacenEmpresa(){

    }

    /**
     * Consulta las existencias disponibles de compras confirmadas con existencia mayor a cero,
     * filtradas por tipo de compra y opcionalmente por empresa/intercompañía.
     *
     * @param  int  $tipo  Tipo de compra (1=General, 2=Macro, 3=TI).
     * @param  int|null  $intercompania  ID de la empresa solicitante.
     */
    public function getAlmacenDisponible( $tipo, $intercompania = null ){
        $almacen = DB::table('com_almacen as ca')
        ->join('com_detalle_solicitud as cds', 'ca.com_detalle_solicitud_id', '=', 'cds.id')
        ->join('com_cat_unidades_medida as ccum', 'ccum.id', '=', 'cds.cat_unidades_medida_id')
        ->join('com_solicitudes_compra as csc', 'csc.id', '=', 'cds.solicitudes_compra_id')
        ->join('com_catalogo_sistemas_auto as ccsa', 'ccsa.id', '=', 'csc.com_cat_sistemas_auto_id')
        ->where('cds.confirmado', 1)
        ->where('csc.tipo', $tipo)
        ->where('ca.existencia','>', 0)
        ->when($intercompania, function ($query, $intercompania) {
            return $query->where('csc.empresa', $intercompania);
        })
        ->select([
            'ca.id',
            'csc.empresa',
            'csc.usuario_destino',
            'ca.fecha_actualizacion',
            'ccsa.sistema as categoria',
            'ca.existencia',
            'ccum.nombre as unidad',
            'cds.descripcion',
            'cds.observaciones'
        ])
        ->get();

        return  response()->json([
            'status' => 'success',
            'data' => $almacen,
            'message' => "Existencias recuperadas correctamente"
        ]);
    }

    /**
     * Consulta el historial de salidas y entregas a técnicos por empresa y tipo.
     *
     * @param  \Illuminate\Http\Request  $request  Contiene opcionalmente 'intercompania' y 'tipo'.
     */
    public function getSalidas(Request $request){

        $data = EntregaTecnicos::with(
            'movimientosEntrega.entrada.detalle.unidadMedida',
            'movimientosEntrega.almacenProducto.producto.unidadMedida')
            ->when($request->filled('intercompania'), function ($query) use ($request) {
                return $query->where('empresa', $request->intercompania);
            })
            ->when($request->filled('tipo'), function ($query) use ($request) {
                return $query->where('tipo', $request->tipo);
            })
            ->get();

        return  response()->json([
            'status' => 'success',
            'data' => SalidasResource::collection($data),
            'message' => "Movimientos recuperadas correctamente"
        ]);
    }

    /**
     * Recupera el detalle de una salida de almacén específica por su ID.
     *
     * @param  int  $idSalida  ID de la entrega a técnico.
     */
    public function getDetalleSalida($idSalida){

        $data =  EntregaTecnicos::with('movimientosEntrega.entrada.detalle.unidadMedida')->where('id', $idSalida)->first();

        return response();
    }

    /**
     * Genera el numero de control para almacen de productos
     */
    function generarNumeroControl($intercompania, $tipoCompra)
    {

        $prefijo = $intercompania.'-'.$tipoCompra.'-';
        $ultimo = Almacen::where('codigo_producto','LIKE', $prefijo.'%')->orderBy('id', 'desc')->first('codigo_producto');
        if ($ultimo) {
            $ultimoNro = $ultimo->codigo_producto;
            $numero = intval(substr($ultimoNro, strlen($prefijo))) + 1;
        } else {
            $numero = 1;
        }

        $nuevoNro = $prefijo . str_pad($numero, 5, '0', STR_PAD_LEFT);
        return $nuevoNro;
    }

    /**
     * Ejecuta el análisis de similitud y homologación histórica de descripciones de productos.
     *
     * @param  \Illuminate\Http\Request  $request  Contiene opcionalmente 'limite' y 'umbral'.
     * @param  \Modules\Compras\Services\HomologadorService  $service  Servicio de homologación de texto.
     */
    public function pruebaHomologador(
        Request $request,
        HomologadorService $service
    ) {
        $datos = $request->validate([
            'limite' => 'sometimes|integer|min:1|max:20000',
            'umbral' => 'sometimes|numeric|min:0.50|max:1',
        ]);

        return response()->json(
            $service->analizar(
                (int) ($datos['limite'] ?? 20000),
                (float) ($datos['umbral'] ?? 0.70),
            )
        );
    }

}
