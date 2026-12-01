<?php

namespace Modules\Compras\Http\Controllers;

use App\Exports\EasyGasExport;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
// use Maatwebsite\Excel\Excel;
use Maatwebsite\Excel\Facades\Excel;
use Modules\Compras\Models\SolcitudDiesel;
use Modules\Compras\Services\DispersionDiesel;
use Modules\Compras\Transformers\ExhibicionRecargaTokaResource;

/**
 * Controlador para la consulta, detalle y exportación de plantillas de dispersión de diésel Toka / EasyGas.
 */
class DispersionesDieselController extends Controller
{
    /** @var DispersionDiesel */
    protected $dispersionDiesel;

    /**
     * Inicializa el servicio de dispersión de combustible.
     *
     * @param DispersionDiesel $dispersionDiesel
     */
    public function __construct( DispersionDiesel $dispersionDiesel)
    {
        $this->dispersionDiesel = $dispersionDiesel;
    }
    /**
     * Obtiene el listado de dispersiones de diésel registradas.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index()
    {
        $data = $this->dispersionDiesel->getDispersionesDiesel();

        return response()->json([
            'status' => 'success',
            'data' => $data,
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
     * Store a newly created resource in storage.
     */
    public function store(Request $request): RedirectResponse
    {
        //
    }

    /**
     * Obtiene el detalle de una solicitud de diésel y sus exhibiciones de dispersión por vehículo.
     *
     * @param int|string $id ID de la solicitud de diésel
     */
    public function show($id)
        {
            $solicitud = SolcitudDiesel::findOrFail($id);

            $dispersiones = [];

            for ($i = 1; $i <= $solicitud->exibiciones; $i++) {
                $data = DB::connection('dashboard')
                    ->select('CALL SP_GetDispersionDiesel(?, ?)', [$id, $i]);

                $dispersiones[] = [
                    'numero_exhibicion' => $i,
                    'vehiculos' => ExhibicionRecargaTokaResource::collection($data),
                ];
            }

            return response()->json([
                'status' => 'success',
                'data' => [
                    'solicitud'    => $solicitud,
                    'dispersiones' => $dispersiones,
                ],
                'message' => 'Datos recuperados correctamente'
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

    /**
     * Genera y descarga el archivo Excel plantilla de dispersión (EasyGas) para la dispersión indicada.
     *
     * @param int|string $id ID de la solicitud de diésel
     * @param int $noDispersion Número de exhibición o dispersión
     */
    public function descargarDispersion($id, $noDispersion =  1){
            $data = DB::connection('dashboard')->select('CALL SP_GetPalntillaDispersionDiesel(?, ?)', [$id, $noDispersion]);
                    return Excel::download(
                        new EasyGasExport($data),
                        'GenerarPedidoDeAltas.xlsx'
                    );
    }

}
