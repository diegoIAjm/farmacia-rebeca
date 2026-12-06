<?php

use App\Http\Controllers\Admin\ConfiguracionController;
use App\Http\Controllers\Admin\SucursalController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Caja\CorteCajaController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Inventario\InventarioController;
use App\Http\Controllers\Inventario\LoteController;
use App\Http\Controllers\Inventario\PrecioController;
use App\Http\Controllers\Inventario\ProductoController;
use App\Http\Controllers\Operaciones\SolicitudController;
use App\Http\Controllers\Operaciones\TransferenciaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Reportes\AuditoriaController;
use App\Http\Controllers\Reportes\ReporteController;
use App\Http\Controllers\Ventas\SucursalesVentasController;
use App\Http\Controllers\Ventas\VentaController;
use Illuminate\Support\Facades\Route;

// Raíz
// Si el usuario está logueado → dashboard.
// Si no → login. Nunca mostramos la Welcome de Laravel.

Route::get('/', function () {
    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
});

// Rutas autenticadas

Route::middleware('auth')->group(function () {

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Perfil
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

    // Ventas
    Route::prefix('/ventas')->name('ventas.')->group(function () {
        Route::get('/pos', [VentaController::class, 'pos'])->name('pos')->middleware('permiso:usar_pos');
        Route::post('/', [VentaController::class, 'store'])->name('store')->middleware('permiso:usar_pos');
        Route::get('/historial', [VentaController::class, 'index'])->name('historial')->middleware('permiso:ver_ventas_propias');
        Route::get('/sucursales', [SucursalesVentasController::class, 'index'])->name('sucursales')->middleware('superadmin');
        Route::get('/{venta}', [VentaController::class, 'show'])->name('show')->middleware('permiso:ver_ventas_propias');
        Route::post('/{venta}/anular', [VentaController::class, 'anular'])->name('anular')->middleware('permiso:anular_ventas');
    });

    // Caja
    Route::get('/caja/corte', [CorteCajaController::class, 'create'])->name('caja.corte')->middleware('permiso:hacer_corte_caja');
    Route::post('/caja/corte', [CorteCajaController::class, 'store'])->name('caja.corte.store')->middleware('permiso:hacer_corte_caja');

    // Inventario
    Route::prefix('/inventario')->name('inventario.')->group(function () {
        Route::get('/', [InventarioController::class, 'index'])->name('index')->middleware('permiso:ver_inventario');
        Route::get('/agregar', [InventarioController::class, 'create'])->name('agregar')->middleware('permiso:crear_productos');
        Route::post('/', [InventarioController::class, 'store'])->name('store')->middleware('permiso:crear_productos');
        Route::put('/lotes/{lote}', [LoteController::class, 'update'])->name('lotes.update')->middleware('permiso:editar_inventario');
        Route::delete('/lotes/{lote}', [LoteController::class, 'destroy'])->name('lotes.destroy')->middleware('permiso:eliminar_inventario');
        Route::put('/productos/{producto}', [ProductoController::class, 'update'])->name('productos.update')->middleware('permiso:editar_productos');
        Route::put('/productos/{producto}/precio', [PrecioController::class, 'update'])->name('precios.update')->middleware('permiso:editar_inventario');
    });

    // Operaciones
    Route::prefix('/operaciones')->name('operaciones.')->group(function () {
        Route::get('/solicitudes', [SolicitudController::class, 'index'])->name('solicitudes')->middleware('permiso:crear_solicitudes');
        Route::post('/solicitudes', [SolicitudController::class, 'store'])->name('solicitudes.store')->middleware('permiso:crear_solicitudes');
        Route::put('/solicitudes/{solicitud}', [SolicitudController::class, 'update'])->name('solicitudes.update')->middleware('permiso:crear_solicitudes');
        Route::post('/solicitudes/{solicitud}/aprobar', [SolicitudController::class, 'aprobar'])->name('solicitudes.aprobar')->middleware('permiso:aprobar_solicitudes');
        Route::post('/solicitudes/{solicitud}/rechazar', [SolicitudController::class, 'rechazar'])->name('solicitudes.rechazar')->middleware('permiso:rechazar_solicitudes');
        Route::post('/solicitudes/{solicitud}/cancelar', [SolicitudController::class, 'cancelar'])->name('solicitudes.cancelar')->middleware('permiso:crear_solicitudes');

        Route::get('/transferencias', [TransferenciaController::class, 'index'])->name('transferencias')->middleware('permiso:recibir_transferencias');
        Route::post('/transferencias', [TransferenciaController::class, 'store'])->name('transferencias.store')->middleware('permiso:ejecutar_transferencias');
        Route::post('/transferencias/{transferencia}/recibir', [TransferenciaController::class, 'recibir'])->name('transferencias.recibir')->middleware('permiso:recibir_transferencias');
        Route::post('/transferencias/{transferencia}/cancelar', [TransferenciaController::class, 'cancelar'])->name('transferencias.cancelar')->middleware('permiso:ejecutar_transferencias');
    });

    // Admin - Usuarios
    Route::prefix('/admin/usuarios')
        ->name('admin.usuarios.')
        ->middleware(['auth', 'permiso:ver_usuarios'])
        ->group(function () {
            Route::get('/', [UserController::class, 'index'])->name('index');
            Route::post('/', [UserController::class, 'store'])->name('store')->middleware('permiso:crear_usuarios');
            Route::put('/{user}', [UserController::class, 'update'])->name('update')->middleware('permiso:editar_usuarios');
            Route::delete('/{user}', [UserController::class, 'destroy'])->name('destroy')->middleware('permiso:eliminar_usuarios');
            Route::post('/{user}/activar', [UserController::class, 'activate'])->name('activate')->middleware('permiso:eliminar_usuarios');
            Route::post('/{user}/reset-password', [UserController::class, 'resetPassword'])->name('reset-password')->middleware('permiso:editar_usuarios');
        });

    // Admin - Sucursales y parámetros
    Route::prefix('/admin')->name('admin.')->middleware('superadmin')->group(function () {
        Route::get('/sucursales', [SucursalController::class, 'index'])->name('sucursales')->defaults('tab', 'sucursales');
        Route::post('/sucursales', [SucursalController::class, 'store'])->name('sucursales.store');
        Route::put('/sucursales/{sucursal}', [SucursalController::class, 'update'])->name('sucursales.update');
        Route::post('/sucursales/{sucursal}/toggle', [SucursalController::class, 'toggle'])->name('sucursales.toggle');
        Route::get('/configuracion', [SucursalController::class, 'index'])->name('configuracion')->defaults('tab', 'parametros');
        Route::put('/configuracion', [ConfiguracionController::class, 'update'])->name('configuracion.update');
    });

    // Reportes
    Route::prefix('/reportes')->name('reportes.')->group(function () {
        Route::get('/ventas', [ReporteController::class, 'ventas'])->name('ventas')->middleware('permiso:ver_reportes_sucursal');
        Route::get('/ranking', [ReporteController::class, 'ranking'])->name('ranking')->middleware('permiso:ver_reportes_sucursal');
        Route::get('/auditoria', [AuditoriaController::class, 'index'])->name('auditoria')->middleware('permiso:ver_auditoria');
    });
});

require __DIR__.'/auth.php';
