<?php

use Illuminate\Support\Facades\Route;

use Modules\Ubos\Http\Controllers\UbosController;
use Modules\Ubos\Http\Controllers\CatalogoUboController;
use Modules\Ubos\Http\Controllers\ConceptoCedulaController;
use Modules\Ubos\Http\Controllers\EmpresaController;
use Modules\Ubos\Http\Controllers\GiroNegocioController;
use Modules\Ubos\Http\Controllers\ProveedorGasController;
use Modules\Ubos\Http\Controllers\RubroUboController;
use Modules\Ubos\Http\Controllers\UnidadOperativaController;
use Modules\Ubos\Http\Controllers\CedulaCapturaController;
use Modules\Ubos\Http\Controllers\ReporteUboController;
use Modules\Ubos\Http\Controllers\CedulaCostoController;
use Modules\Ubos\Http\Controllers\CedulaGastosController;
use Modules\Ubos\Http\Controllers\CedulaIngresosController;
use Modules\Ubos\Http\Controllers\CedulaOtrosController;
use Modules\Ubos\Http\Controllers\InterciasController;
/*
 *--------------------------------------------------------------------------
 * API Routes
 *--------------------------------------------------------------------------
 *
 * Here is where you can register API routes for your application. These
 * routes are loaded by the RouteServiceProvider within a group which
 * is assigned the "api" middleware group. Enjoy building your API!
 *
*/
/*
Route::middleware(['auth:sanctum'])->prefix('v1')->group(function () {
    Route::apiResource('ubos', UbosController::class)->names('ubos');
});
*/
Route::prefix('ubo')->group(function () {
    // 1. Endpoints CRUD Individuales para cada Catálogo Maestro
    Route::prefix('catalogos')->group(function () {
        Route::get('/bootstrap', [CatalogoUboController::class, 'index']); // Carga inicial combinada opcional
        Route::apiResource('giros', GiroNegocioController::class);
        Route::apiResource('empresas', EmpresaController::class);
        Route::apiResource('unidades-operativas', UnidadOperativaController::class);
        Route::apiResource('rubros-ubo', RubroUboController::class);
        Route::apiResource('proveedores-gas', ProveedorGasController::class);
        Route::apiResource('conceptos-cedula', ConceptoCedulaController::class);
    });

     // 2. Apertura General e Importación de Balanza
    Route::get('/periodos/abrir', [CedulaCapturaController::class, 'obtenerPeriodo']);
    Route::get('/periodos/balanza', [CedulaCapturaController::class, 'consultarBalanza']);
    Route::post('/periodos/sincronizar-balanza', [CedulaCapturaController::class, 'sincronizarBalanza']);
    Route::post('/periodos/{periodo}/importar-balanza', [CedulaCapturaController::class, 'importarBalanza']);

    // 3. Controladores dedicados por Cédula (Ingresos, Costo, Gastos)
    Route::get('/periodos/cedula-ingresos', [CedulaIngresosController::class, 'show']);
    Route::put('/periodos/{periodo}/cedula-ingresos', [CedulaIngresosController::class, 'update']);

    Route::get('/periodos/cedula-costo', [CedulaCostoController::class, 'show']);
    Route::put('/periodos/{periodo}/cedula-costo', [CedulaCostoController::class, 'update']);

    Route::get('/periodos/cedula-gastos', [CedulaGastosController::class, 'show']);
    Route::put('/periodos/{periodo}/cedula-gastos', [CedulaGastosController::class, 'update']);

    Route::get('/periodos/cedula-otros', [CedulaOtrosController::class, 'show']);
    Route::put('/periodos/{periodo}/cedula-otros', [CedulaOtrosController::class, 'update']);
    Route::post('/periodos/{periodo}/cedula-otros/sincronizar', [CedulaOtrosController::class, 'sincronizarDesdeCedulas']);

    // Endpoints adicionales de retrocompatibilidad
    Route::put('/periodos/{periodo}/cedula-ventas', [CedulaCapturaController::class, 'guardarCedulaVentas']);
    Route::put('/periodos/{periodo}/cedula-gastos-otros', [CedulaCapturaController::class, 'guardarCedulaGastosYOtros']);

    // 4. Consultas de Reportes de Alta Velocidad (< 5ms sobre ubo_snapshot_mensual) y Drill-Down
    Route::get('/reportes/dashboard-direccion', [ReporteUboController::class, 'dashboardDireccion']);
    Route::get('/reportes/consolidado-plantas', [ReporteUboController::class, 'consolidadoMultiPlanta']);
    Route::get('/reportes/sabana-anual/{unidadOperativaId}', [ReporteUboController::class, 'sabanaAnualPlanta']);
    Route::get('/reportes/comparativo/{unidadOperativaId}', [ReporteUboController::class, 'comparativoPlanta']);
    Route::post('/reportes/recalcular/{unidadOperativaId}', [ReporteUboController::class, 'recalcularPlanta']);
    Route::get('/reportes/drill-down/{unidadOperativaId}/{rubroId}', [ReporteUboController::class, 'drillDownRubro']);

    // 5. Portal de Movimientos y Conciliación Intercompañías (basado en balanzas sincronizadas + catálogo datos.xlsx)
    Route::prefix('intercias')->group(function () {
        Route::get('/resumen', [InterciasController::class, 'resumen']);
        Route::post('/analizar-csv', [InterciasController::class, 'analizarCsv']);

        Route::get('/catalogo', [InterciasController::class, 'obtenerCatalogo']);
        Route::post('/catalogo/importar-csv', [InterciasController::class, 'importarCatalogoCsv']);

        Route::post('/catalogo/empresas', [InterciasController::class, 'crearEmpresa']);
        Route::put('/catalogo/empresas/{empresa}', [InterciasController::class, 'actualizarEmpresa']);
        Route::delete('/catalogo/empresas/{empresa}', [InterciasController::class, 'eliminarEmpresa']);

        Route::post('/catalogo/alias', [InterciasController::class, 'crearAlias']);
        Route::put('/catalogo/alias/{alias}', [InterciasController::class, 'actualizarAlias']);
        Route::delete('/catalogo/alias/{alias}', [InterciasController::class, 'eliminarAlias']);

        Route::post('/catalogo/tipos-cuenta', [InterciasController::class, 'guardarTipoCuenta']);
        Route::delete('/catalogo/tipos-cuenta/{tipoCuenta}', [InterciasController::class, 'eliminarTipoCuenta']);
    });

});
