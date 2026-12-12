<?php

namespace Modules\Ubos\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Modules\Ubos\Models\BalanzaComprobacion;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class UbosController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return view('ubos::index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('ubos::create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
       
        //Convertirlos explicitamente a su tipo ya que pasan como tipo string
        //Y los booleanos los pasa como "0" y "1" en la consulta, por eso 
        //Se tratan primero como integers
        $id = intval($request->Empresa);
        $Ejerc = intval($request->Ejercicio);
        $Month = intval($request->Mes);
        $nivelMax = intval($request->NivelMaximo);
        $request->CalcularPorcentajeParticipacion == 1 ? $CalcularPorcentajeParticipacion = 'TRUE' : $CalcularPorcentajeParticipacion = 'FALSE';
        $request->IncluirPolizasAjuste == 1 ? $IncluirPolizasAjuste = 'TRUE' : $IncluirPolizasAjuste = 'FALSE';
        $request->MostrarCuentasEnCero == 1 ? $MostrarCuentasEnCero = 'TRUE' : $MostrarCuentasEnCero = 'FALSE';
        $request->IncluirPolizasAjusteSuma == 1 ? $IncluirPolizasAjusteSuma = 'TRUE' : $IncluirPolizasAjusteSuma = 'FALSE';

        $registros = DB::connection('a3')->select(
            'SELECT * FROM a3web.co_rep_balanza_comprobacion(?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id,
                $Ejerc,
                $Month,
                $request->CuentaInicial,
                $request->CuentaFinal,
                $nivelMax,
                FALSE,
                FALSE,
                FALSE,
                FALSE,
            ]
        );
        
        return response()->json($registros);
        
    }

    /**
     * Show the specified resource.
     */
    public function show($id)
    {
        return view('ubos::show');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        return view('ubos::edit');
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
