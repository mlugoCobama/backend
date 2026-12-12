<?php

namespace Modules\Compras\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

//Models
use Modules\Compras\Models\CatUnidadesMedidas;
//Transformers
use Modules\Compras\Transformers\CatUnidadesMedidaResource;
// Utilities
/**
 * Controlador para la administración del catálogo de unidades de medida (pzas, litros, kg, servicios, etc.).
 */
class CatUnidadesMedidaController extends Controller

{

    /**
     * Recupera todos los registros activos del catálogo de unidades de medida.
     */
    public function index()
    {
        $data = CatUnidadesMedidaResource::collection((CatUnidadesMedidas::active()->get()));
        return $data;
    }


    /**
     * Guarda un nuevo registro de unidad de medida.
     *
     * @param Request $request
     */
    public function store(Request $request)
    {
        $unidadMedida = CatUnidadesMedidas::create($request->all());
        return response()->json([
                'status' => 'success',
                'message' => 'Se ha guardado correctamente',
                'data' => new CatUnidadesMedidaResource($unidadMedida)
            ]);
    }

    /**
     * Recupera una unidad de medida por su identificador.
     *
     * @param int|string $id
     */
    public function show($id)
    {
        return CatUnidadesMedidas::where('id', $id)->get();
    }


    /**
     * Actualiza un registro específico de unidad de medida.
     *
     * @param Request $request
     * @param int|string $id
     */
    public function update(Request $request, $id)
    {
        $unidadMedida = CatUnidadesMedidas::find($id);

        if(!$unidadMedida){
            return response()->json([
                'status' => 'error',
                'message' => 'El registro que intentas modificar no existe',
                'data' => ''
            ]);
        }

        $unidadMedida->update([
            'nombre' => $request->nombre,
            'abreviatura' => $request->abreviatura,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Se ha actualizado correctamente',
            'data' => ''
        ]);
    }

    /**
     * Desactiva lógicamente el registro de la unidad de medida (activo = 0).
     *
     * @param int|string $id
     */
    public function destroy($id)
    {
        $unidadMedida = CatUnidadesMedidas::find($id);

        if(!$unidadMedida){
            return response()->json([
                'status' => 'error',
                'message' => 'El registro que intentas eliminar no existe',
                'data' => ''
            ]);
        }

        $unidadMedida->update([
            'activo' => 0
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Se ha eliminado correctamente',
            'data' => ''
        ]);
    }
}
