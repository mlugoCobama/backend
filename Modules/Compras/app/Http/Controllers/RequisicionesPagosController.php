<?php

namespace Modules\Compras\Http\Controllers;

use App\Enums\Pagos\EstatusCorte;
use App\Enums\Pagos\FrecuenciaPago;
use App\Enums\Pagos\OrigenModulo;
use App\Enums\Pagos\PrioridadPago;
use App\Enums\Pagos\TipoInstrumentoPago;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Compras\Services\PagosCorteService;
use Modules\Compras\Transformers\PagCorteResource;
use Modules\Compras\Transformers\RequisicionPagoResource;

class RequisicionesPagosController extends Controller
{

    /**
     * Servicio para la gestión de cotizaciones y proveedores.
     */
    protected $reqPagosService;

    public function __construct(
        PagosCorteService $reqPagosService,
    ) {
        $this->reqPagosService = $reqPagosService;
    }


    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {

        $filtros = [
           'empresa' => $request->query('empresa'),
        ];

        $result = $this->reqPagosService->obtenerPendientes($filtros);

        return response()->json([
            'status' => 'success',
            'data' => $result['data'],
            'message' => 'Datos recuperados correctamente'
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
     * Crea y guarda un nuevo corte de pago con las obligaciones seleccionadas.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'empresa'                       => ['required', 'max:100'],
            'fecha_programada_pago'         => ['required', 'date'],
            'institucion_financiera_pago'   => ['nullable', 'string', 'max:150'],
            'cuenta_contable_pago'          => ['nullable', 'string', 'max:100'],
            'observaciones_tesoreria'       => ['nullable', 'string'],
            'partidas'                      => ['required', 'array', 'min:1'],
            'partidas.*.obligacion_id'      => ['required', 'integer', 'distinct', 'exists:pag_obligaciones,id'],
            'partidas.*.monto_a_pagar'      => ['required', 'numeric', 'gt:0'],
            'partidas.*.prioridad_corte'    => ['nullable', 'integer', Rule::enum(PrioridadPago::class)],
            'partidas.*.observaciones_pago' => ['nullable', 'string'],
        ]);

        try {
            $usuarioId = (int) $request->user()->id;
            $corte = $this->reqPagosService->crearCorte($validated, $usuarioId);

            return response()->json([
                'status'  => 'success',
                'message' => 'Corte de pago creado correctamente',
                'data'    => $corte,
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación al crear el corte.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al crear corte de pago: ' . $e->getMessage(), [
                'usuario_id' => $request->user()?->id,
                'exception'  => $e,
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Error al crear el corte de pago: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Crea una solicitud de pago directa por lote (una o varias facturas/gastos) con folio consecutivo SP-0000X.
     *
     * Acepta multipart/form-data con `partidas[i][...]` o un campo JSON `data` con archivos `factura_pdf_i` / `factura_xml_i`.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function storeSolicitudPago(Request $request): JsonResponse
    {
        $payload = $request->has('data') && is_string($request->input('data'))
            ? (json_decode($request->input('data'), true) ?? [])
            : $request->all();

        $empresaGlobal = $payload['intercompania'] ?? $payload['empresa'] ?? null;
        $observacionesGenerales = $payload['observaciones_generales'] ?? $payload['comentario'] ?? null;

        if (isset($payload['partidas']) && is_array($payload['partidas'])) {
            $partidas = array_values($payload['partidas']);
        } elseif (isset($payload['descripcion'])) {
            $partidas = [$payload];
        } else {
            $partidas = [];
        }

        foreach ($partidas as $index => $partida) {
            if (!isset($partida['factura_pdf']) || !($partida['factura_pdf'] instanceof \Illuminate\Http\UploadedFile)) {
                $pdfFile = $request->file("partidas.{$index}.factura_pdf")
                    ?? $request->file("factura_pdf_{$index}")
                    ?? ($index === 0 ? $request->file('factura_pdf') : null);
                $partidas[$index]['factura_pdf'] = $pdfFile;
            }

            if (!isset($partida['factura_xml']) || !($partida['factura_xml'] instanceof \Illuminate\Http\UploadedFile)) {
                $xmlFile = $request->file("partidas.{$index}.factura_xml")
                    ?? $request->file("factura_xml_{$index}")
                    ?? ($index === 0 ? $request->file('factura_xml') : null);
                $partidas[$index]['factura_xml'] = $xmlFile;
            }
        }

        $validator = Validator::make(
            [
                'intercompania'           => $empresaGlobal,
                'observaciones_generales' => $observacionesGenerales,
                'partidas'                => $partidas,
            ],
            [
                'intercompania'                    => ['nullable', 'max:100'],
                'observaciones_generales'          => ['nullable', 'string'],
                'partidas'                         => ['required', 'array', 'min:1'],
                'partidas.*.intercompania'         => ['nullable', 'max:100'],
                'partidas.*.empresa'               => ['nullable', 'max:100'],
                'partidas.*.origen_modulo'         => ['nullable', 'integer', Rule::enum(OrigenModulo::class)],
                'partidas.*.descripcion'           => ['required', 'string', 'max:500'],
                'partidas.*.beneficiario'          => ['nullable', 'string', 'max:200'],
                'partidas.*.rfc_beneficiario'      => ['nullable', 'string', 'max:20'],
                'partidas.*.proveedor_id'          => ['nullable', 'integer'],
                'partidas.*.banco'                 => ['nullable', 'string', 'max:100'],
                'partidas.*.cuenta'                => ['nullable', 'string', 'max:50'],
                'partidas.*.cuenta_clabe'          => ['nullable', 'string', 'max:50'],
                'partidas.*.convenio'              => ['nullable', 'string', 'max:50'],
                'partidas.*.linea_captura'         => ['nullable', 'string', 'max:100'],
                'partidas.*.cuenta_contable'       => ['nullable', 'string', 'max:120'],
                'partidas.*.importe'               => ['nullable', 'numeric', 'gt:0'],
                'partidas.*.monto_total'           => ['nullable', 'numeric', 'gt:0'],
                'partidas.*.metodo_pago'           => ['nullable', 'string', Rule::in(['PUE', 'PPD'])],
                'partidas.*.frecuencia_pago'       => ['nullable', 'integer', Rule::enum(FrecuenciaPago::class)],
                'partidas.*.prioridad'             => ['nullable', 'integer', Rule::enum(PrioridadPago::class)],
                'partidas.*.tipo_instrumento'      => ['nullable', 'integer', Rule::enum(TipoInstrumentoPago::class)],
                'partidas.*.fecha_vencimiento'     => ['nullable', 'date'],
                'partidas.*.permite_pago_parcial'  => ['nullable'],
                'partidas.*.es_recuperable'        => ['nullable'],
                'partidas.*.comentario'            => ['nullable', 'string'],
                'partidas.*.factura_pdf'           => ['nullable', 'file', 'mimes:pdf'],
                'partidas.*.factura_xml'           => ['nullable', 'file', 'extensions:xml'],
            ]
        );

        if ($validator->fails()) {
            return response()->json([
                'status'  => 'error',
                'message' => $validator->errors()->first() ?? 'Error de validación en la solicitud de pago.',
                'errors'  => $validator->errors(),
            ], 422);
        }

        try {
            $usuarioId = (int) $request->user()->id;
            $resultado = $this->reqPagosService->crearSolicitudPagoLote(
                $partidas,
                $empresaGlobal,
                $usuarioId,
                $observacionesGenerales
            );

            return response()->json([
                'status'  => 'success',
                'message' => "Solicitud de pago {$resultado['origen_folio']} registrada correctamente",
                'data'    => [
                    'origen_folio'   => $resultado['origen_folio'],
                    'total_partidas' => $resultado['total_partidas'],
                    'monto_total'    => $resultado['monto_total'],
                    'obligaciones'   => RequisicionPagoResource::collection($resultado['obligaciones']),
                ],
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? 'Error de validación al registrar la solicitud de pago.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al crear solicitud de pago por lote: ' . $e->getMessage(), [
                'usuario_id' => $request->user()?->id,
                'exception'  => $e,
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Error al registrar la solicitud de pago: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Lista todos los cortes de pago disponibles, con filtro opcional por empresa y otros criterios.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function listarCortes(Request $request): JsonResponse
    {
        $filtros = $request->only([
            'empresa',
            'estatus',
            'fecha_inicio',
            'fecha_fin',
            'buscar',
        ]);

        $cortes = $this->reqPagosService->listarCortes($filtros);

        return response()->json([
            'status'  => 'success',
            'message' => 'Cortes recuperados correctamente',
            'data'    =>  PagCorteResource::collection($cortes),
        ]);
    }

    /**
     * Muestra un corte de pago específico con sus detalles, obligaciones y firmas.
     *
     * @param int|string $id ID del corte de pago
     * @return JsonResponse
     */
    public function show($id): JsonResponse
    {
        $corte = $this->reqPagosService->obtenerCortePorId((int) $id);

        if (!$corte) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Corte de pago no encontrado.',
                'data'    => null,
            ], 404);
        }

        return response()->json([
            'status'  => 'success',
            'message' => 'Corte de pago recuperado correctamente',
            'data'    => new PagCorteResource($corte),
        ]);
    }

    /**
     * Rechaza/cancela una obligación de pago registrando el motivo y recalculando cortes activos si aplica.
     *
     * @param Request $request
     * @param int|string $id ID de la obligación de pago
     * @return JsonResponse
     */
    public function rechazarPago(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'observaciones' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $usuarioId = (int) $request->user()->id;
            $obligacion = $this->reqPagosService->rechazarObligacion(
                (int) $id,
                trim($validated['observaciones']),
                $usuarioId
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Pago rechazado correctamente.',
                'data'    => new RequisicionPagoResource(
                    $obligacion->load(['ultimoComentario.usuario:id,name', 'proveedor'])
                ),
            ]);
        } catch (ModelNotFoundException) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Obligación de pago no encontrada.',
            ], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? 'No se pudo rechazar el pago.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al rechazar obligación de pago: ' . $e->getMessage(), [
                'obligacion_id' => $id,
                'usuario_id'    => $request->user()?->id,
                'exception'     => $e,
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Error al rechazar el pago: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Registra la autorización de Gerencia Administrativa o Gerencia General sobre un corte de pago (requiere 2FA).
     *
     * @param Request $request
     * @param int|string $id ID del corte de pago
     * @return JsonResponse
     */
    public function autorizarCorte(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'gerencia' => ['required', 'string', Rule::in(['gerencia_administrativa', 'gerencia_general'])],
        ]);

        try {
            $usuarioId = (int) $request->user()->id;
            $corte = $this->reqPagosService->autorizarCorte(
                (int) $id,
                $validated['gerencia'],
                $usuarioId
            );

            $mensaje = $corte->estatus === EstatusCorte::AUTORIZADO
                ? 'Requisición autorizada completamente y lista para Tesorería.'
                : 'Autorización registrada correctamente.';

            return response()->json([
                'status'  => 'success',
                'message' => $mensaje,
                'data'    => new PagCorteResource($corte),
            ]);
        } catch (ModelNotFoundException) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Corte de pago no encontrado.',
            ], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? 'No se pudo autorizar el corte de pago.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al autorizar corte de pago: ' . $e->getMessage(), [
                'corte_id'   => $id,
                'gerencia'   => $validated['gerencia'],
                'usuario_id' => $request->user()?->id,
                'exception'  => $e,
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Error al autorizar el corte de pago: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Devuelve una partida de un corte autorizado a pagos pendientes (EN_ESPERA) por falta de recursos.
     *
     * @param Request $request
     * @param int|string $id ID del corte de pago
     * @return JsonResponse
     */
    public function devolverPartida(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'detalle_id'    => ['required', 'integer'],
            'observaciones' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $usuarioId = (int) $request->user()->id;
            $corte = $this->reqPagosService->devolverPartidaCorte(
                (int) $id,
                (int) $validated['detalle_id'],
                trim($validated['observaciones']),
                $usuarioId
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Partida devuelta a pagos pendientes correctamente.',
                'data'    => new PagCorteResource($corte),
            ]);
        } catch (ModelNotFoundException) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Corte o partida no encontrados.',
            ], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? 'No se pudo devolver la partida.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al devolver partida del corte: ' . $e->getMessage(), [
                'corte_id'   => $id,
                'detalle_id' => $validated['detalle_id'],
                'usuario_id' => $request->user()?->id,
                'exception'  => $e,
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Error al devolver la partida: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Envía a pago un corte autorizado registrando comentarios de Tesorería (pasa a ENVIADO_PAGO).
     *
     * @param Request $request
     * @param int|string $id ID del corte de pago
     * @return JsonResponse
     */
    public function enviarAPago(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'observaciones_tesoreria' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $usuarioId = (int) $request->user()->id;
            $corte = $this->reqPagosService->enviarCorteAPago(
                (int) $id,
                $validated['observaciones_tesoreria'] ?? null,
                $usuarioId
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Requisición enviada al encargado de pagos correctamente.',
                'data'    => new PagCorteResource($corte),
            ]);
        } catch (ModelNotFoundException) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Corte de pago no encontrado.',
            ], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? 'No se pudo enviar el corte a pago.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al enviar corte a pago: ' . $e->getMessage(), [
                'corte_id'   => $id,
                'usuario_id' => $request->user()?->id,
                'exception'  => $e,
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Error al enviar el corte a pago: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Registra como pagada una partida individual de un corte en estatus ENVIADO_PAGO.
     *
     * @param Request $request
     * @param int|string $id ID del corte de pago
     * @return JsonResponse
     */
    public function registrarPagoPartida(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'detalle_id'          => ['required', 'integer'],
            'referencia_bancaria' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $usuarioId = (int) $request->user()->id;
            $corte = $this->reqPagosService->registrarPagoPartida(
                (int) $id,
                (int) $validated['detalle_id'],
                $validated['referencia_bancaria'] ?? null,
                $usuarioId
            );

            $mensaje = $corte->estatus === EstatusCorte::PAGADO
                ? 'Pago registrado y requisición completada como PAGADA.'
                : 'Pago de la partida registrado correctamente.';

            return response()->json([
                'status'  => 'success',
                'message' => $mensaje,
                'data'    => new PagCorteResource($corte),
            ]);
        } catch (ModelNotFoundException) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Corte o partida no encontrados.',
            ], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? 'No se pudo registrar el pago de la partida.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al registrar pago de partida: ' . $e->getMessage(), [
                'corte_id'   => $id,
                'detalle_id' => $validated['detalle_id'],
                'usuario_id' => $request->user()?->id,
                'exception'  => $e,
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Error al registrar el pago de la partida: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Marca todas las partidas activas restantes de un corte ENVIADO_PAGO como pagadas y cierra el corte.
     *
     * @param Request $request
     * @param int|string $id ID del corte de pago
     * @return JsonResponse
     */
    public function aplicarPago(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'observaciones_tesoreria' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $usuarioId = (int) $request->user()->id;
            $corte = $this->reqPagosService->aplicarPagoCorte(
                (int) $id,
                $validated['observaciones_tesoreria'] ?? null,
                $usuarioId
            );

            return response()->json([
                'status'  => 'success',
                'message' => 'Todas las partidas fueron registradas como pagadas.',
                'data'    => new PagCorteResource($corte),
            ]);
        } catch (ModelNotFoundException) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Corte de pago no encontrado.',
            ], 404);
        } catch (ValidationException $e) {
            return response()->json([
                'status'  => 'error',
                'message' => collect($e->errors())->flatten()->first() ?? 'No se pudieron marcar las partidas como pagadas.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Error al aplicar pago del corte: ' . $e->getMessage(), [
                'corte_id'   => $id,
                'usuario_id' => $request->user()?->id,
                'exception'  => $e,
            ]);

            return response()->json([
                'status'  => 'error',
                'message' => 'Error al registrar los pagos del corte: ' . $e->getMessage(),
            ], 500);
        }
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
    public function update(Request $request, $id)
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
}
