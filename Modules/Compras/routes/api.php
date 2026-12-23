<?php

use Illuminate\Support\Facades\Route;

use Modules\Compras\Http\Controllers\CatUnidadesMedidaController;
use Modules\Compras\Http\Controllers\ProveedoresController;
use Modules\Compras\Http\Controllers\SolicitudesCompraController;
use Modules\Compras\Http\Controllers\ExpedientesProveedoresController;
use Modules\Compras\Http\Controllers\CotizacionesController;
use Modules\Compras\Http\Controllers\OrdenesComprasController;
use Modules\Compras\Http\Controllers\DocumentosOrdenesComprasController;
use Modules\Compras\Http\Controllers\CatUnidadesController;
use Modules\Compras\Http\Controllers\SolicitudesMacroController;
use Modules\Compras\Http\Controllers\CatSistemasAutoController;
use Modules\Compras\Http\Controllers\AcuseEntregaController;
use Modules\Compras\Http\Controllers\AlmacenComprasConrollerController;
use Modules\Compras\Http\Controllers\CatalogoPreciosController;
use Modules\Compras\Http\Controllers\CatalogoProductosController;
use Modules\Compras\Http\Controllers\UsuariosController;
use Modules\Compras\Http\Controllers\DetalleSolicitudController;
use Modules\Compras\Http\Controllers\CatTiposMantenimientoController;
use Modules\Compras\Http\Controllers\ComprasController;
use Modules\Compras\Http\Controllers\DispersionesDieselController;
use Modules\Compras\Http\Controllers\ReportesComprasController;
use Modules\Compras\Http\Controllers\SyncController;
use Modules\Compras\Http\Controllers\TagController;
use Modules\Compras\Http\Controllers\TokaController;
use Modules\Compras\Http\Controllers\AlmacenProductosController;
use Modules\Compras\Http\Controllers\RequisicionesPagosController;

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

Route::middleware(['auth:sanctum'])->prefix('compras')->group(function () {
// Route::prefix('compras')->group(function () {
    Route::resource('CatalogoUnidades', CatUnidadesController::class);
    Route::resource('CatalogoUnidadesMedida', CatUnidadesMedidaController::class);
    Route::get('Proveedores/datos-pago/{rfc}', [ProveedoresController::class, 'getDatosPagoPorRfc'])->name('Proveedores.getDatosPagoPorRfc');
    Route::resource('Proveedores', ProveedoresController::class);
    Route::resource('SolicitudesCompras', SolicitudesCompraController::class);
    Route::resource('ExpedientesProveedores', ExpedientesProveedoresController::class);
    Route::resource('Cotizaciones', CotizacionesController::class);
    Route::resource('OrdenesCompras', OrdenesComprasController::class);
    Route::resource('DocumentosOrdenesCompras', DocumentosOrdenesComprasController::class);
    Route::resource('Usuarios', UsuariosController::class);
    Route::resource('SolicitudesMacro', SolicitudesMacroController::class);
    Route::resource('DetallesSolicitud', DetalleSolicitudController::class);
    Route::resource('CatalogoSistemasAuto', CatSistemasAutoController::class);
    Route::resource('CatalogoTiposMantenimiento', CatTiposMantenimientoController::class);
    Route::resource('AcuseEntrega', AcuseEntregaController::class);
    Route::resource('ReportesCompras', ReportesComprasController::class);
    Route::resource('AlmacenCompras', AlmacenComprasConrollerController::class);
    Route::resource('Toka', TokaController::class);
    Route::resource('DispersionesDiesel', DispersionesDieselController::class);
    Route::resource('Tags', TagController::class);
    Route::resource('Compras', ComprasController::class);
    Route::resource('CatalogoProductos', CatalogoProductosController::class);
    Route::resource('CatalogoPrecios', CatalogoPreciosController::class);
    Route::resource('AlmacenProductos', AlmacenProductosController::class);

    Route::get('RequisicionesPagos/cortes', [RequisicionesPagosController::class, 'listarCortes'])->name('RequisicionesPagos.listarCortes');
    Route::post('RequisicionesPagos/solicitud-pago', [RequisicionesPagosController::class, 'storeSolicitudPago'])->name('RequisicionesPagos.storeSolicitudPago');
    Route::post('RequisicionesPagos/{id}/rechazar', [RequisicionesPagosController::class, 'rechazarPago'])->name('RequisicionesPagos.rechazarPago');
    Route::post('RequisicionesPagos/{id}/autorizar', [RequisicionesPagosController::class, 'autorizarCorte'])->name('RequisicionesPagos.autorizarCorte')->middleware('verify.2fa');
    Route::post('RequisicionesPagos/{id}/devolver-partida', [RequisicionesPagosController::class, 'devolverPartida'])->name('RequisicionesPagos.devolverPartida');
    Route::post('RequisicionesPagos/{id}/enviar-pago', [RequisicionesPagosController::class, 'enviarAPago'])->name('RequisicionesPagos.enviarAPago');
    Route::post('RequisicionesPagos/{id}/registrar-pago-partida', [RequisicionesPagosController::class, 'registrarPagoPartida'])->name('RequisicionesPagos.registrarPagoPartida');
    Route::post('RequisicionesPagos/{id}/aplicar-pago', [RequisicionesPagosController::class, 'aplicarPago'])->name('RequisicionesPagos.aplicarPago');
    Route::resource('RequisicionesPagos', RequisicionesPagosController::class);

    Route::post('AlmacenProductos/Existencias/Filtro', [AlmacenProductosController::class, 'getExistenciasAlmacen'])->name('AlmacenProductos.getExistenciasAlmacen');
    Route::post('AlmacenProductos/Movimientos', [AlmacenProductosController::class, 'getMoviemientosAlmacen'])->name('AlmacenProductos.getMovimientosAlmacen');
    Route::post('AlmacenProductos/Salidas/Subir/Acuse', [AlmacenProductosController::class, 'subirAcuse'])->name('AlmacenProductos.subirAcuse');


    Route::post('CatalogoPrecios/Comparativa', [CatalogoPreciosController::class, 'obtenerPreciosComparativa'])->name('CatalogoPrecios.comparativa');

    Route::post('/CatalogoProductos/tipo/{id}',[CatalogoProductosController::class, 'index'])->name('CatalogoProductos.porTipo');

    Route::get( '/almacen/analisis-historial',[AlmacenComprasConrollerController::class, 'pruebaHomologador'])->name('Almacen.pruebaHomologador');
    Route::post('/Solicitudes/{intercompania}/{id}',[SolicitudesCompraController::class, 'index'])->name('SolicitudesCompras.solicitudes');
    Route::post('/enviar-solicitud-cotizacion', [SolicitudesCompraController::class, 'enviarSolicitudCotizacion'])->name('SolicitudesCompra.enviarSolicitudCotizacion');
    Route::post('/reenviar-solicitud-cotizacion', [SolicitudesCompraController::class, 'reenviarCorreo'])->name('SolicitudesCompra.reenviarCorreo');
    Route::get('/SolicitudCompra/{id}',[SolicitudesCompraController::class, 'getSolicitud'])->name('SolicitudesCompras.getSolicitud');
    Route::post('/devolver-solicitud-revision', [SolicitudesCompraController::class, 'devolverSolicitudEstatusAnterior'])->name('SolicitudesCompras.devolverSolicitudRevision');
    Route::post('/SolicitudesCompras/actualiza-solicitud', [SolicitudesCompraController::class, 'actualizarSolicitudCompra'])->name('SolicitudesCompras.actualizarSolicitudCompra');
    Route::get('/autorizacion-solicitud-gerencia/{campo}/{necesarias}/{id}', [SolicitudesCompraController::class, 'autorizeFromEmail'])->name('confirm.accion')->middleware('signed');
    //Route::get('/autorizacion-solicitud-gerencia/{id}', [SolicitudesCompraController::class, 'autorizeFromEmail']);
    Route::get('/get-seguimiento-solicitud/{idSolicitud}', [SolicitudesCompraController::class, 'getSeguimientoSolicitud'])->name('SolicitudesCompras.getSeguimientoSolicitud');
    Route::post('/cancelar-solicitud', [SolicitudesCompraController::class, 'cancelarSolicitud'])->name('SolicitudesCompras.cancelarSolicitud');


    Route::post('/SolicitudesCompras/Macro/actualiza-solicitud', [SolicitudesMacroController::class, 'actualizarSolicitudCompra'])->name('SolicitudesCompras.actualizarSolicitudCompraMacro');
    Route::post('/Solicitudes/Macro/{intercompania}/{id}',[SolicitudesMacroController::class, 'index'])->name('SolicitudesMacro.solicitudes');


    Route::get('/getProveedores',[ProveedoresController::class, 'getProveedores'])->name('Proveedores.getProveedores');
    Route::post('/Proveedores/{id}', [ProveedoresController::class, 'update'])->name('Proveedores.actualizar');
    Route::get('/getCatProveedores/{tipo}',[ProveedoresController::class, 'getCatalogoProveedores'])->name('Proveedores.getCatalogoProveedores');


    Route::get('/Cotizaciones/volver-a-cotizar/{id}', [CotizacionesController::class, 'recotizar'])->name('Cotizaciones.recotizar');

    Route::post('/Cotizaciones/devolver-a-cotizacion/{id}', [CotizacionesController::class, 'devolveraCotizacion'])->name('Cotizaciones.devolveraCotizacion');
    Route::put('/autorizar-cotizacion/{id}',[CotizacionesController::class, 'autorizarCotizacion'])->name('Cotizaciones.autorizarCotizacion');
    Route::post('/autorizar-cotizacion' ,[CotizacionesController::class, 'storeAutorizacionCotizacion'])->name('Cotizaciones.storeAutorizacionCotizacion')->middleware('verify.2fa');
    Route::post('/autorizar-cotizacion-bp' ,[CotizacionesController::class, 'storeAutorizacionCotizacion'])->name('Cotizaciones.storeAutorizacionCotizacion');

    Route::post('/solicitar-autorizacion/{id}',[CotizacionesController::class, 'limpiarAutorizaciones'])->name('Cotizaciones.solicitaAutorizacion');


    Route::post('/autorizar-orden-compra', [OrdenesComprasController::class, 'autorizarOrden'])->name('OrdenesCompras.autorizarOrden');
    Route::post('/autorizar-apago-orden-compra', [OrdenesComprasController::class, 'autorizarOrdenPago'])->name('OrdenesCompras.autorizarOrdenPago');
    //*Ruta para generar pdf
    Route::get('/consulta-datos-pdf/{id}',[OrdenesComprasController::class, 'descargarOrdenCompra'])->name('OrdenesCompras.consultaDatosPDF');
    Route::get('/preview-orden-compra-pdf/{id}',[OrdenesComprasController::class, 'previewOrdenCompra'])->name('OrdenesCompras.previewOrdenCompra');
    //*Ruta para leer el XML
    Route::get('/leer-xml/{id}',[OrdenesComprasController::class, 'leerXML'])->name('OrdenesCompras.leerXML');
    Route::post('/solictar-surtido-orden-compra', [OrdenesComprasController::class, 'solicitarSurtido'])->name('OrdenesCompra.solicitarSurtido');
    Route::post('/cambiar-proveedor-seleccionado', [OrdenesComprasController::class, 'cambiarProveedorSeleccionado'])->name('OrdenesCompra.cambiarProveedorSeleccionado');
    Route::get('/marcar-como-finalizada/{idOrdenCompra}', [OrdenesComprasController::class, 'markAsFinalizada'])->name('OrdenesCompra.markAsFinalizada');
    Route::post('/rechazar-orden-compra', [OrdenesComprasController::class, 'rechazarOrdenCompra'])->name('OrdenesCompra.rechazarOrdenCompra');


    Route::get('/get-data-xml/{id}', [DocumentosOrdenesComprasController::class, 'leerYProcesarXML'])->name('OrdenesCompras.leerYProcesarXML');
    // Ruta test
    Route::post('/save-files-factura', [DocumentosOrdenesComprasController::class, 'subirDocumento'])->name('DocumentosOrdenesCompras.saveFilesFactura');


    Route::get('/getUserByEmail/{correo}', [UsuariosController::class, 'getDataUsuario'])->name('Usuarios.getDataUsuario');
    Route::get('/getUserById/{correo}', [UsuariosController::class, 'showById'])->name('Usuarios.showById');
    Route::get('/getTecnicos', [UsuariosController::class, 'getTecnicos'])->name('Usuarios.getTecnicos');


    Route::get('/getExsitencias/{tipo}/{intercompania}', [AlmacenComprasConrollerController::class, 'getAlmacenDisponible'])->name('Almacen.getAlmacenDisponible');
    Route::post('/getMovimientos', [AlmacenComprasConrollerController::class, 'getSalidas'])->name('Almacen.getSalidas');


    //*Rutas para el catalogo de vehiculos
    Route::post('/importar-datos-seguro', [CatUnidadesController::class, 'importarDatosSeguro'])->name('CatUnidades.importarDatosSeguro');
    Route::get('/recuperar-autotanques/{intercompania}', [CatUnidadesController::class, 'getAutotanques'])->name('CatUnidades.getAutotanques');
    Route::get('/recuperar-gastos-vehiculo/{id}', [CatUnidadesController::class, 'getGastoUnidad'])->name('CatUnidades.getGastoUnidad');
    Route::get('/descargar-gastos-vehiculo/{id}', [CatUnidadesController::class, 'descargarGastosUnidad'])->name('CatUnidades.descargarGastosUnidad');
    Route::get('/recuperar-comentarios-vehiculo/{id}', [CatUnidadesController::class, 'getObservaciones'])->name('CatUnidades.getObservaciones');
    Route::get('/recuperar-polizas-vehiculo/{id}', [CatUnidadesController::class, 'getDatosPoliza'])->name('CatUnidades.getDatosPoliza');
    Route::post('/autorizar-alta-vehiculo', [CatUnidadesController::class, 'autorizarVehiculo'])->name('CatUnidades.autorizarVehiculo');
    Route::post('/CatalogoUnidades/SolicitaToka', [CatUnidadesController::class, 'saveSolicitudRecargaToka'])->name('CatUnidades.saveSolicitudRecargaToka');
    Route::post('/CatalogoUnidades/DispersaToka', [CatUnidadesController::class, 'saveRecargaToka'])->name('CatUnidades.saveRecargaToka');
    Route::post('/CatalogoUnidades/NotificarDispersion', [CatUnidadesController::class, 'notificarDispersion'])->name('CatUnidades.notificarDispersion');
    Route::get('/CatalogoUnidades/ParqueVehicularToka/{id}', [CatUnidadesController::class, 'getParqueWithToka'])->name('CatUnidades.getParqueWithToka');
    Route::get('/CatalogoUnidades/{id}/{tipo}', [CatUnidadesController::class, 'show'])->name('CatUnidades.unidadesxtipo');

    Route::get('/toka/clientes', [TokaController::class, 'getClientesToka'])->name('Toka.getClientes');

    Route::get('/DispersionesDiesel/Plantilla/{id}/{noDipsersion}', [DispersionesDieselController::class, 'descargarDispersion'])->name('DispersionesDiesel.descargarDispersion');
    Route::post('/asignar-permisos-kanban', [UsuariosController::class, 'asignar'])->name('Usuarios.asignarPermisosKanban');
    Route::post('/Cotizaciones/subir-doc-cotizacion-destiempo', [CotizacionesController::class, 'uploadOutTimeCotizacion'])->name('Cotizaciones.uploadOutTimeCotizacion');

});

Route::prefix('compras')->group(function(){
    Route::post('/productos/importar-csv', [AlmacenProductosController::class, 'importarProductos'])->name('AlmacenProductos.importarProductos');
    Route::get('AlmacenProductos/Salida/Formato/{idSalida}', [AlmacenProductosController::class, 'generatePdf'])->name('AlmacenProductos.generatePdf');
    Route::get('entregaRecursos/{id}/{archivo}', [AlmacenProductosController::class, 'getFile'])->name('AlmacenProductos.getFile');
    Route::resource('SyncFacturas', SyncController::class);
    Route::post('/confirmacion-sincronizacion', [SyncController::class, 'confirmar'])->name('SyncFacturas.confirmar');
    Route::get('/documentos/{id}/archivos',[SyncController::class, 'obtenerArchivos'])->name('SyncFacturas.obtenerArchivos');

    Route::post('/importar-autotanques', [CatUnidadesController::class, 'actualizarDatosPV'])->name('CatUnidades.actualizarDatosPV');
    Route::get('/get-seguimiento-solicitud/{idSolicitud}', [SolicitudesCompraController::class, 'getSeguimientoSolicitud'])->name('SolicitudesCompras.getSeguimientoSolicitudPublic');

    //*Ruta para mostra archivos
    Route::get('catalogosPrecios/{id}/{file}', [CatalogoPreciosController::class, 'getFile'])->name('CatPrecioProveedores.getFile');
    Route::get('expedientes/{id}/{file}', [ExpedientesProveedoresController::class, 'getFile'])->name('ExpedientesProveedores.getFile');
    Route::get('cotizaciones/{id}/{file}', [CotizacionesController::class, 'getFile'])->name('Cotizaciones.getFile');
    Route::get('docsOrdenCompra/{id}/{file}', [DocumentosOrdenesComprasController::class, 'getFile'])->name('DocumentosOrdenesCompras.getFile');
    Route::get('ordenesTrabajo/{id}/{file}', [SolicitudesMacroController::class, 'getFile'])->name('SolicitudesMacro.getFile');
    Route::get('acuses/{id}/{file}', [AcuseEntregaController::class, 'getFile'])->name('AcuseEntrega.getFile');
    //*Rutas descarga zip
    Route::get('/descargar-facturas/{id}',[DocumentosOrdenesComprasController::class, 'downloadFacturas'])->name('DocumentosOrdenesCompras.downloadFacturas');
    Route::get('/descargar-expediente/{id}',[ExpedientesProveedoresController::class, 'downloadExpediente'])->name('ExpedientesProveedores.downloadExpediente');
    Route::get('/download-xml/{folder}/{id}/{file}', [DocumentosOrdenesComprasController::class, 'downloadXML'])->name('DocumentosOrdenesCompras.downloadXML');



    // Rutas de consulta de solicitudes sin autenticación
    Route::get('/SolicitudesNa/{intercompania}/{id}',[SolicitudesCompraController::class, 'index'])->name('SolicitudesCompras.solicitudesNa1');
    Route::get('/SolicitudesNa/Macro/{intercompania}/{id}',[SolicitudesMacroController::class, 'index'])->name('SolicitudesMacro.solicitudesNa2');
    Route::get('/download/SolicutdesCompras/{tipo}/{estatus}/{fechaInicial}/{fechaFinal}',[ReportesComprasController::class, 'downloadSolicitudes'])->name('SolicitudesMacro.downloadSolicitudes');

    //* rutas para reportes mensuales

    Route::get('/ReportesCompras/GatoMensualConcentrado/{fechaInicial}/{fechaFinal}/{tipo}', [ReportesComprasController::class, 'getGastoEmpresasConcentrado'])->name('ReportesCompras.getGastoEmpresasConcentrado');
    Route::get('/ReportesCompras/GatoMensualDetalle/{intercompania}/{fechaInicial}/{fechaFinal}/{tipo}', [ReportesComprasController::class, 'getGastoEmpresaDetalle'])->name('ReportesCompras.getGastoEmpresaDetalle');
    Route::get('/ReportesCompras/ComprasMacro/Concentrado', [ReportesComprasController::class, 'descargarConcentradoMacroGlobal'])->name('descargarConcentradoMacroGlobal');
    Route::get('/ReportesCompras/ComprasGenerales/Concentrado', [ReportesComprasController::class, 'descargarConcentradoGeneralesGlobal'])->name('descargarConcentradoGeneralGlobal');
    Route::get('/ReportesCompras/ComprasGeneralesTi/Concentrado', [ReportesComprasController::class, 'descargarConcentradoGeneralesTiGlobal'])->name('descargarConcentradoGeneralTiGlobal');
    // Exportar solo una empresa
    Route::get('/gasto-empresa/{empresa}/{fechaInicial}/{fechaFinal}/{tipo}', [ReportesComprasController::class, 'exportEmpresa'])->name('ReportesCompras.exportEmpresa');
    // Exportar concentrado
    Route::get('/gastos-concentrado/{fechaInicial}/{fechaFinal}/{tipo}', [ReportesComprasController::class, 'exportConcentrado'])->name('ReportesCompras.exportConcentrado');
    // Exportar multireporte
    Route::get('/gastos-mensuales/{fechaInicial}/{fechaFinal}/{tipo}', [ReportesComprasController::class, 'exportMulti'])->name('ReportesCompras.exportMulti');
    // Multi-hoja
    Route::get('/reportes/gastos/concentrado', [ReportesComprasController::class, 'descargarConcentrado'])->name('ReportesCompras.descargarConcentrado');
    // Individual por empresa
    Route::get('/reportes/gastos/detalle/{intercompania}', [ReportesComprasController::class, 'descargarDetalleEmpresa'])->name('ReportesCompras.descargarDetalleEmpresa');
    Route::get('/reportes/workflow/concentrado/{tipo}', [ReportesComprasController::class, 'getReporteEstatus'])->name('ReportesCompras.getReporteEstatus');

    Route::get('proveedores/export-excel',[ProveedoresController::class, 'exportExcel'])->name('Proveedores.exportExcel');
});

Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/all-permisos', [UsuariosController::class, 'getAllPermission'])->name('consultas.permisos');
    Route::post('/permisos/guardar', [UsuariosController::class, 'saveOrUpdatePermissions'])->name('consultas.permisos.guardar');
});
