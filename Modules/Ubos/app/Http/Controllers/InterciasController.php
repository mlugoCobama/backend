<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;

use Modules\Ubos\Models\CatInterciaAlias;
use Modules\Ubos\Models\CatInterciaEmpresa;
use Modules\Ubos\Models\CatInterciaTipoCuenta;

use Modules\Ubos\Services\InterciasService;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InterciasController extends Controller
{
    /**
     * GET /api/ubo/intercias/resumen?anio=2026&mes=9&giro_id=&unidad_operativa_id=&intercia_empresa_id=&tipo_cuenta=&solo_tipo_cta=0&incluir_misma_empresa=0&ocultar_sin_movimiento=0
     * Consulta las balanzas sincronizadas del periodo, busca coincidencias contra el catálogo
     * de homologación (datos.xlsx) y retorna KPIs, coincidencias, conciliación espejo, matriz y alertas.
     */
    public function resumen(Request $request, InterciasService $service): JsonResponse
    {
        $validated = $request->validate([
            'anio'                   => 'required|integer|min:2020|max:2050',
            'mes'                    => 'required|integer|min:1|max:12',
            'giro_id'                => 'nullable|integer|exists:ubos.cat_giros_negocio,id',
            'unidad_operativa_id'    => 'nullable|integer|min:0',
            'intercia_empresa_id'    => 'nullable|integer|min:0',
            'tipo_cuenta'            => 'nullable|string|in:CLIENTES,DEUDORES,PROVEEDORES,ACREEDORES,APORTACIONES,INVERSIONES,CUENTA_PUENTE,OTROS',
            'solo_tipo_cta'          => 'nullable|boolean',
            'incluir_misma_empresa'  => 'nullable|boolean',
            'ocultar_sin_movimiento' => 'nullable|boolean',
        ]);

        $resultado = $service->obtenerResumenIntercias([
            'anio'                   => (int) $validated['anio'],
            'mes'                    => (int) $validated['mes'],
            'giro_id'                => !empty($validated['giro_id']) ? (int) $validated['giro_id'] : null,
            'unidad_operativa_id'    => !empty($validated['unidad_operativa_id']) ? (int) $validated['unidad_operativa_id'] : null,
            'intercia_empresa_id'    => !empty($validated['intercia_empresa_id']) ? (int) $validated['intercia_empresa_id'] : null,
            'tipo_cuenta'            => $validated['tipo_cuenta'] ?? null,
            'solo_tipo_cta'          => $request->boolean('solo_tipo_cta', false),
            'incluir_misma_empresa'  => $request->boolean('incluir_misma_empresa', false),
            'ocultar_sin_movimiento' => $request->boolean('ocultar_sin_movimiento', false),
        ]);

        return response()->json($resultado);
    }

    /**
     * POST /api/ubo/intercias/analizar-csv
     * Permite subir o pegar uno o varios archivos CSV de balanzas para analizar coincidencias
     * y conciliación espejo al vuelo usando el catálogo homologado en BD.
     */
    public function analizarCsv(Request $request, InterciasService $service): JsonResponse
    {
        $archivos = [];

        if ($request->hasFile('archivos')) {
            $request->validate([
                'archivos'   => 'required|array|min:1',
                'archivos.*' => 'required|file|mimes:csv,txt|max:10240',
            ]);

            foreach ($request->file('archivos') as $file) {
                $archivos[] = [
                    'nombre' => pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME),
                    'csv'    => file_get_contents($file->getRealPath()) ?: '',
                ];
            }
        } else {
            $validated = $request->validate([
                'balanzas'          => 'required|array|min:1',
                'balanzas.*.nombre' => 'nullable|string|max:150',
                'balanzas.*.csv'    => 'required|string',
            ]);

            foreach ($validated['balanzas'] as $b) {
                $archivos[] = [
                    'nombre' => $b['nombre'] ?? 'BALANZA',
                    'csv'    => $b['csv'],
                ];
            }
        }

        $resultado = $service->analizarBalanzasCsv($archivos, [
            'solo_tipo_cta'          => $request->boolean('solo_tipo_cta', false),
            'incluir_misma_empresa'  => $request->boolean('incluir_misma_empresa', false),
            'ocultar_sin_movimiento' => $request->boolean('ocultar_sin_movimiento', false),
            'tipo_cuenta'            => $request->input('tipo_cuenta'),
        ]);

        return response()->json($resultado);
    }

    // =========================================================================
    // CATÁLOGO DE HOMOLOGACIÓN (EMPRESAS CANÓNICAS, ALIAS Y TIPOS DE CUENTA)
    // =========================================================================

    /**
     * GET /api/ubo/intercias/catalogo
     */
    public function obtenerCatalogo(): JsonResponse
    {
        $empresas = CatInterciaEmpresa::with(['aliases', 'empresa'])
            ->orderBy('nombre_canonico')
            ->get();

        $tiposCuenta = CatInterciaTipoCuenta::orderBy('tipo_cuenta')
            ->orderBy('prefijo_cuenta')
            ->get();

        return response()->json([
            'empresas'     => $empresas,
            'tipos_cuenta' => $tiposCuenta,
            'totales'      => [
                'empresas'     => $empresas->count(),
                'aliases'      => $empresas->sum(fn ($e) => $e->aliases->count()),
                'tipos_cuenta' => $tiposCuenta->count(),
            ],
        ]);
    }

    /**
     * POST /api/ubo/intercias/catalogo/empresas
     */
    public function crearEmpresa(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nombre_canonico' => 'required|string|max:150',
            'empresa_id'      => 'nullable|integer|exists:ubos.empresas,id',
            'grupo_negocio'   => 'nullable|string|in:GAS,AUTOS,CORPORATIVO,INMOBILIARIA,OTRO',
            'activo'          => 'boolean',
            'alias_inicial'   => 'nullable|string|max:200',
        ]);

        $norm = InterciasService::normalizarTexto($data['nombre_canonico']);
        if ($norm === '') {
            return response()->json(['message' => 'El nombre canónico no es válido.'], 422);
        }

        $empresa = CatInterciaEmpresa::updateOrCreate(
            ['nombre_normalizado' => $norm],
            [
                'nombre_canonico' => trim($data['nombre_canonico']),
                'empresa_id'      => $data['empresa_id'] ?? null,
                'grupo_negocio'   => $data['grupo_negocio'] ?? InterciasService::inferirGrupoNegocio($norm),
                'activo'          => $data['activo'] ?? true,
            ]
        );

        // Registrar el nombre canónico como alias base automáticamente
        CatInterciaAlias::firstOrCreate(
            [
                'nombre_normalizado'  => $norm,
                'solo_prefijo_cuenta' => '',
            ],
            [
                'intercia_empresa_id' => $empresa->id,
                'nombre_alias'        => $empresa->nombre_canonico,
                'activo'              => true,
            ]
        );

        // Si viene un alias inicial (ej. desde la pestaña "Sin Homologar"), registrarlo también
        if (!empty($data['alias_inicial'])) {
            $aliasNorm = InterciasService::normalizarTexto($data['alias_inicial']);
            if ($aliasNorm !== '') {
                CatInterciaAlias::updateOrCreate(
                    [
                        'nombre_normalizado'  => $aliasNorm,
                        'solo_prefijo_cuenta' => '',
                    ],
                    [
                        'intercia_empresa_id' => $empresa->id,
                        'nombre_alias'        => trim($data['alias_inicial']),
                        'activo'              => true,
                    ]
                );
            }
        }

        return response()->json($empresa->load(['aliases', 'empresa']), 201);
    }

    /**
     * PUT /api/ubo/intercias/catalogo/empresas/{empresa}
     */
    public function actualizarEmpresa(Request $request, CatInterciaEmpresa $empresa): JsonResponse
    {
        $data = $request->validate([
            'nombre_canonico' => 'sometimes|string|max:150',
            'empresa_id'      => 'nullable|integer|exists:ubos.empresas,id',
            'grupo_negocio'   => 'sometimes|string|in:GAS,AUTOS,CORPORATIVO,INMOBILIARIA,OTRO',
            'activo'          => 'boolean',
        ]);

        if (isset($data['nombre_canonico'])) {
            $norm = InterciasService::normalizarTexto($data['nombre_canonico']);
            $duplicada = CatInterciaEmpresa::where('nombre_normalizado', $norm)
                ->where('id', '!=', $empresa->id)
                ->exists();
            if ($duplicada) {
                return response()->json(['message' => 'Ya existe otra empresa canónica con ese nombre.'], 422);
            }
            $data['nombre_canonico'] = trim($data['nombre_canonico']);
            $data['nombre_normalizado'] = $norm;
        }

        $empresa->update($data);

        return response()->json($empresa->load(['aliases', 'empresa']));
    }

    /**
     * DELETE /api/ubo/intercias/catalogo/empresas/{empresa}
     */
    public function eliminarEmpresa(CatInterciaEmpresa $empresa): JsonResponse
    {
        $empresa->delete();
        return response()->json(['message' => 'Empresa canónica y sus alias eliminados correctamente.']);
    }

    /**
     * POST /api/ubo/intercias/catalogo/alias
     */
    public function crearAlias(Request $request): JsonResponse
    {
        $data = $request->validate([
            'intercia_empresa_id' => 'required|integer|exists:ubos.cat_intercias_empresas,id',
            'nombre_alias'        => 'required|string|max:200',
            'solo_prefijo_cuenta' => 'nullable|string|max:30',
            'activo'              => 'boolean',
        ]);

        $norm = InterciasService::normalizarTexto($data['nombre_alias']);
        if ($norm === '') {
            return response()->json(['message' => 'El nombre del alias no es válido.'], 422);
        }

        $prefijo = trim((string) ($data['solo_prefijo_cuenta'] ?? ''));

        $alias = CatInterciaAlias::updateOrCreate(
            [
                'nombre_normalizado'  => $norm,
                'solo_prefijo_cuenta' => $prefijo,
            ],
            [
                'intercia_empresa_id' => (int) $data['intercia_empresa_id'],
                'nombre_alias'        => trim($data['nombre_alias']),
                'activo'              => $data['activo'] ?? true,
            ]
        );

        return response()->json($alias->load('interciaEmpresa'), 201);
    }

    /**
     * PUT /api/ubo/intercias/catalogo/alias/{alias}
     */
    public function actualizarAlias(Request $request, CatInterciaAlias $alias): JsonResponse
    {
        $data = $request->validate([
            'intercia_empresa_id' => 'sometimes|integer|exists:ubos.cat_intercias_empresas,id',
            'nombre_alias'        => 'sometimes|string|max:200',
            'solo_prefijo_cuenta' => 'nullable|string|max:30',
            'activo'              => 'boolean',
        ]);

        if (isset($data['nombre_alias'])) {
            $data['nombre_alias'] = trim($data['nombre_alias']);
            $data['nombre_normalizado'] = InterciasService::normalizarTexto($data['nombre_alias']);
        }
        if (array_key_exists('solo_prefijo_cuenta', $data)) {
            $data['solo_prefijo_cuenta'] = trim((string) ($data['solo_prefijo_cuenta'] ?? ''));
        }

        $alias->update($data);

        return response()->json($alias->load('interciaEmpresa'));
    }

    /**
     * DELETE /api/ubo/intercias/catalogo/alias/{alias}
     */
    public function eliminarAlias(CatInterciaAlias $alias): JsonResponse
    {
        $alias->delete();
        return response()->json(['message' => 'Alias eliminado correctamente.']);
    }

    /**
     * POST /api/ubo/intercias/catalogo/tipos-cuenta
     */
    public function guardarTipoCuenta(Request $request): JsonResponse
    {
        $data = $request->validate([
            'prefijo_cuenta' => 'required|string|max:30',
            'tipo_cuenta'    => [
                'required',
                'string',
                Rule::in(['CLIENTES', 'DEUDORES', 'PROVEEDORES', 'ACREEDORES', 'APORTACIONES', 'INVERSIONES', 'CUENTA_PUENTE', 'OTROS']),
            ],
            'activo'         => 'boolean',
        ]);

        $natMap = [
            'CLIENTES'      => 'POR_COBRAR',
            'DEUDORES'      => 'POR_COBRAR',
            'PROVEEDORES'   => 'POR_PAGAR',
            'ACREEDORES'    => 'POR_PAGAR',
            'APORTACIONES'  => 'CAPITAL_APORTACIONES',
            'INVERSIONES'   => 'PUENTE_OTROS',
            'CUENTA_PUENTE' => 'PUENTE_OTROS',
            'OTROS'         => 'PUENTE_OTROS',
        ];

        $tipo = CatInterciaTipoCuenta::updateOrCreate(
            ['prefijo_cuenta' => trim($data['prefijo_cuenta'])],
            [
                'tipo_cuenta'         => $data['tipo_cuenta'],
                'naturaleza_intercia' => $natMap[$data['tipo_cuenta']] ?? 'PUENTE_OTROS',
                'activo'              => $data['activo'] ?? true,
            ]
        );

        return response()->json($tipo, 201);
    }

    /**
     * DELETE /api/ubo/intercias/catalogo/tipos-cuenta/{tipoCuenta}
     */
    public function eliminarTipoCuenta(CatInterciaTipoCuenta $tipoCuenta): JsonResponse
    {
        $tipoCuenta->delete();
        return response()->json(['message' => 'Prefijo de cuenta eliminado correctamente.']);
    }

    /**
     * POST /api/ubo/intercias/catalogo/importar-csv
     * Importa el catálogo `datos.xlsx` (guardado como CSV) actualizando empresas, alias y tipos de cuenta.
     */
    public function importarCatalogoCsv(Request $request, InterciasService $service): JsonResponse
    {
        if ($request->hasFile('archivo_csv')) {
            $request->validate(['archivo_csv' => 'required|file|mimes:csv,txt|max:5120']);
            $contenido = file_get_contents($request->file('archivo_csv')->getRealPath()) ?: '';
        } else {
            $validated = $request->validate(['csv_texto' => 'required|string']);
            $contenido = $validated['csv_texto'];
        }

        $resumen = $service->importarCatalogoDesdeCsv($contenido);

        return response()->json([
            'message' => 'Catálogo de homologación importado correctamente.',
            'resumen' => $resumen,
        ]);
    }
}
