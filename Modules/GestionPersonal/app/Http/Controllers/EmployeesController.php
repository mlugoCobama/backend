<?php

namespace Modules\GestionPersonal\Http\Controllers;

use App\Enums\GestionPersonal\TipoDocumentoEmpleado;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\GestionPersonal\Http\Requests\StoreEmployeeRecordRequest;
use Modules\GestionPersonal\Models\Employees;
use Modules\GestionPersonal\Models\EmployeesRecord;
use Throwable;

class EmployeesController extends Controller
{
    private string $dbConnection = 'biometricos';
    private string $disk = 'local';
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        return view('gestionpersonal::index');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        return view('gestionpersonal::create');
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreEmployeeRecordRequest $request, int $employeeId)
    {
        if (!Employees::whereKey($employeeId)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'El empleado especificado no existe.',
            ], 404);
        }

        $carpeta = "empleados/{$employeeId}";
        $marcaTiempo = now()->format('YmdHis');
        $archivosSubidos = []; // Para limpiar el disco si falla la BD

        try {
            $guardados = DB::connection($this->dbConnection)->transaction(function () use (
                $request,
                $employeeId,
                $carpeta,
                $marcaTiempo,
                &$archivosSubidos
            ) {
                $resultado = [];

                foreach (TipoDocumentoEmpleado::cases() as $tipo) {
                    $key = $tipo->value;

                    if (!$request->hasFile($key)) {
                        continue;
                    }

                    $ultimaVersion = EmployeesRecord::withTrashed()
                        ->deEmpleado($employeeId)
                        ->delTipo($key)
                        ->lockForUpdate()
                        ->max('version') ?? 0;

                    $nuevaVersion = $ultimaVersion + 1;

                    $archivo = $request->file($key);
                    $extension = strtolower($archivo->getClientOriginalExtension());
                    $nombreArchivo = "{$key}_{$employeeId}_v{$nuevaVersion}_{$marcaTiempo}.{$extension}";

                    $rutaGuardada = $archivo->storeAs($carpeta, $nombreArchivo, $this->disk);

                    if (!$rutaGuardada) {
                        throw new \RuntimeException("No se pudo guardar el archivo para {$key}.");
                    }

                    $archivosSubidos[] = $rutaGuardada;

                    EmployeesRecord::deEmpleado($employeeId)
                        ->delTipo($key)
                        ->actuales()
                        ->update(['es_actual' => false]);

                    $registro = EmployeesRecord::create([
                        'employee_id'     => $employeeId,
                        'tipo_documento'  => $key,
                        'version'         => $nuevaVersion,
                        'es_actual'       => true,
                        'ruta_archivo'    => $rutaGuardada,
                        'nombre_original' => $archivo->getClientOriginalName(),
                        'mime_type'       => $archivo->getClientMimeType(),
                        'tamano_bytes'    => $archivo->getSize(),
                        'estatus'         => 'pendiente',
                        'subido_por'      => $request->user()?->id,
                    ]);

                    $resultado[$key] = $this->generarUrlArchivo($registro);
                }

                return $resultado;
            });

            return response()->json([
                'success' => true,
                'message' => 'Expediente guardado correctamente.',
                'data'    => $guardados,
            ], 201);
        } catch (Throwable $e) {
            if (!empty($archivosSubidos)) {
                Storage::disk($this->disk)->delete($archivosSubidos);
            }

            return response()->json([
                'success' => false,
                'message' => 'Error al guardar el expediente.',
                'error'   => config('app.debug') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Show the specified resource.
     */
    public function show($id)
    {
        $registros = EmployeesRecord::deEmpleado($id)
            ->actuales()
            ->get();

        $expediente = [];

        foreach ($registros as $registro) {
            $key = is_string($registro->tipo_documento)
                ? $registro->tipo_documento
                : $registro->tipo_documento->value;

            $expediente[$key] = $this->generarUrlArchivo($registro);
        }

        return response()->json([
            'success' => true,
            'data'    => $expediente,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit($id)
    {
        return view('gestionpersonal::edit');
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

    public function verArchivo(int $recordId, string $filename)
    {
        $registro = EmployeesRecord::findOrFail($recordId);

        abort_unless(Storage::disk($this->disk)->exists($registro->ruta_archivo), 404);

        return Storage::disk($this->disk)->response(
            $registro->ruta_archivo,
            $registro->nombre_original,
            ['Content-Type' => $registro->mime_type ?? 'application/octet-stream']
        );
    }

    private function generarUrlArchivo(EmployeesRecord $registro)
    {
        if ($this->disk === 'public') {
            return Storage::disk('public')->url($registro->ruta_archivo);
        }

        // La extensión al final de la URL asegura que tu regex en Angular
        // /\.(jpg|jpeg|png|gif|webp)(\?.*)?$/i detecte correctamente imágenes vs PDF
        return URL::temporarySignedRoute(
            'api.expedientes.archivo',
            now()->addMinutes(30),
            [
                'recordId' => $registro->id,
                'filename' => basename($registro->ruta_archivo),
            ]
        );
    }
}
