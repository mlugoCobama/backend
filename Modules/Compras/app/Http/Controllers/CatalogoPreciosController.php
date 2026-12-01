<?php

namespace Modules\Compras\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Compras\Http\Requests\StoreCatPreciosRequest;
use Modules\Compras\Models\CatalogoPrecios;
use Modules\Compras\Models\Proveedores;

/**
 * Controlador para la gestión y carga de listas/catálogos de precios de proveedores
 * y consulta comparativa contra productos cotizados.
 */
class CatalogoPreciosController extends Controller
{
    /**
     * Muestra la vista principal del catálogo de precios.
     *
     * @return \Illuminate\Contracts\View\View
     */
    public function index()
    {
        return view('compras::index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('compras::create');
    }

    /**
     * Registra o actualiza en lote los precios de productos por proveedor y sube catálogos en PDF/Excel.
     *
     * @param StoreCatPreciosRequest $request
     */
    public function store(StoreCatPreciosRequest $request)
    {
        $validated = $request->validated();

        try {
            DB::beginTransaction();

            foreach ($validated['productosArray'] as $item) {
                $productoId = $item['producto_id'];

                foreach ($item['preciosProveedores'] as $cotizacion) {
                    CatalogoPrecios::updateOrCreate(
                        [
                            'com_productos_id' => $productoId,
                            'com_proveedores_id' => $cotizacion['proveedor_id'],
                        ],
                        [
                            'precio' => $cotizacion['precio'],
                        ]
                    );
                }
            }

            if ($request->hasFile('archivos_proveedores')) {
                foreach ($request->file('archivos_proveedores') as $proveedorId => $file) {
                    if ($file && $file->isValid()) {
                        $extension = $file->getClientOriginalExtension();

                        $nombreArchivo = "catalogo_precios_{$proveedorId}_" . time().'.'. $extension;
                        $rutaCarpeta = "catalogosPrecios/$proveedorId";
                        $path = $file->storeAs($rutaCarpeta, $nombreArchivo, 'public');
                        Proveedores::where('id', $proveedorId)->update([
                            'catalogo_precios' => $path
                        ]);
                    }
                }
            }

            DB::commit();

            return response()->json([
                 'status' => 'success',
                'message' => 'Catálogo de precios actualizado correctamente.',
                'data' => []
            ], 200);

        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'status' => 'error',
                'message' => 'Error al guardar los precios: ' . $e->getMessage(),
                'data' => []
            ], 500);
        }
    }

    /**
     * Show the specified resource.
     */
    public function show($id)
    {
        return view('compras::show');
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

    /**
     * Obtiene los precios registrados de una lista de productos para un grupo de proveedores para comparativa.
     *
     * @param Request $request
     */
    public function obtenerPreciosComparativa(Request $request)
    {
        $proveedoresIds = $request->input('proveedores', []);
        $productosIds = $request->input('productos', []);

        $precios = CatalogoPrecios::whereIn('com_proveedores_id', $proveedoresIds)
            ->whereIn('com_productos_id', $productosIds)
            ->get(['com_productos_id', 'com_proveedores_id', 'precio']);

        $proveedores = Proveedores::whereIn('id', $proveedoresIds)->get(['id', 'catalogo_precios']);

        return response()->json([
            'success' => true,
            'data' => ['precio' => $precios, 'proveedores' => $proveedores],
        ]);
    }

    /**
     * Descarga o visualiza el archivo del catálogo de precios de un proveedor específico.
     *
     * @param int|string $id ID del proveedor
     * @param string $file Nombre del archivo almacenado
     */
    public function getFile($id, $file)
    {
        $fileName = basename($file);

        $path = storage_path("app/public/catalogosPrecios/{$id}/{$fileName}");
        if (!File::exists($path)) {
            abort(404);
        }

        return response()->file($path);
    }
}
