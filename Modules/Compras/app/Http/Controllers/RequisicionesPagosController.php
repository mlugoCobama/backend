<?php

namespace Modules\Compras\Http\Controllers;

use App\Enums\Pagos\PrioridadPago;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Compras\Services\PagosCorteService;
use Modules\Compras\Transformers\PagCorteResource;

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
            'data' =>$result,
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
