<?php

use Illuminate\Support\Facades\Route;
use Modules\GestionPersonal\Http\Controllers\EmployeesController;
use Modules\GestionPersonal\Http\Controllers\GestionPersonalController;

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

Route::middleware(['auth:sanctum'])->prefix('gestion-personal')->group(function () {
    Route::apiResource('gestionpersonal', GestionPersonalController::class)->names('gestionpersonal');
    Route::get('empleados/{employeeId}/expedientes', [EmployeesController::class, 'show']);
    Route::post('empleados/{employeeId}/expedientes', [EmployeesController::class, 'store']);
});

Route::get('gestion-personal/expedientes/archivo/{recordId}/{filename}', [EmployeesController::class, 'verArchivo'])
    ->middleware('signed')
    ->name('expedientes.archivo');
