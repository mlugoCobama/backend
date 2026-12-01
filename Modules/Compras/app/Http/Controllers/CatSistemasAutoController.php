<?php

namespace Modules\Compras\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\Compras\Models\CatSistemasAuto;
use Modules\Compras\Models\CatTiposMantenimiento;

/**
 * Controlador para la consulta de catálogos de sistemas mecánicos y automotrices.
 */
class CatSistemasAutoController extends Controller
{
    /**
     * Obtiene el catálogo de sistemas automotrices para mantenimiento tipo 2 (Macrotaller).
     *
     */
    public function index()
    {

        $data = CatSistemasAuto::where('tipo', 2)->get();

        return response()->json([
            'satatus' => 'success',
            'message' => 'Conulta realizada correctamente',
            'data' => $data
        ]);
        // return view('compras::index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('compras::create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        //
    }

    /**
     * Obtiene los sistemas automotrices y tipos de mantenimiento asociados al tipo de solicitud indicado.
     *
     * @param int|string $id Tipo de solicitud / categoría de mantenimiento
     */
    public function show($id)
    {
        $data = CatSistemasAuto::where('tipo', $id)->get();
        $data2 = CatTiposMantenimiento::where('tipo', $id)->get();

        return response()->json([
            'satatus' => 'success',
            'message' => 'Conulta realizada correctamente',
            'data' => $data,
            'data2' => $data2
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
    public function update(Request $request, $id): RedirectResponse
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
