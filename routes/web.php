<?php

use App\Http\Controllers\EmailChangeController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\OfflineActionsController;
use App\Http\Controllers\OfflineController;
use App\Http\Controllers\PostponeProductReminderController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ServiceWorkerController;
use App\Http\Controllers\StorageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return redirect('/tenant/login');
});

// Aliasing para auth de Laravel: los invitados que caen en rutas con
// middleware 'auth' (ej. /dashboard) se redirigen al login del panel tenant.
Route::get('/login', function () {
    return redirect('/tenant/login');
})->name('login');

// El dashboard de Breeze se eliminó (2026-09-14): el panel del tenant es la UI real.
// Se mantiene la ruta por compatibilidad de enlaces, pero redirige al panel.
Route::get('/dashboard', function () {
    return redirect('/tenant');
})->middleware('auth')->name('dashboard');

// Manifest de la PWA. El nombre sale de config('app.name') (el default del repo
// es el nombre del producto; la instalación muestra el suyo vía APP_NAME).
Route::get('/manifest.json', ManifestController::class)->name('manifest');

// Service worker de la PWA (Fase 2). En la raíz y con sin middleware de sesión: el
// navegador lo pide en cada revisión y tiene que poder cachear la pantalla offline.
Route::get('/sw.js', ServiceWorkerController::class)->name('service-worker')->withoutMiddleware(['web']);

// Pantalla offline: la sirve el service worker cuando no hay red.
Route::get('/offline', OfflineController::class)->name('offline');

// Carga de acciones sin conexión (PWA Fase 3 punto 15): el formulario se precachea y lo
// que se carga queda en una cola en el celular; cuando vuelve la red el navegador manda
// la cola a los endpoints de abajo. Ver OfflineActionsController.
Route::get('/offline/accion', [OfflineController::class, 'accion'])->name('offline.accion');

// Protected storage files - auth + tenant ownership check
Route::get('/storage/{path}', [StorageController::class, 'show'])
    ->where('path', '.*')
    ->name('storage.protected');

// El perfil de Breeze (/profile) se eliminó (2026-09-14): duplicaba el perfil del panel
// Filament y además incluía el borrado de cuenta, que dejaba el tenant huérfano.
// Ver las tarjetas T10.x del board para el reemplazo in-house.

// T2.8 (2026-09-19): acción "Posponer" del recordatorio de aplicación de producto.
// La firma es la autorización (no se puede forjar el link) y hace falta sesión; la firma
// la valida el controlador porque acepta las dos formas: relativa (links nuevos, sirven
// en cualquier host) y absoluta (notificaciones viejas). Ver PostponeProductReminderController.
Route::middleware(['auth'])->group(function () {
    Route::get('/recordatorios/posponer/{type}/{count}/{action}', PostponeProductReminderController::class)
        ->name('actions.postpone-notification');
});

// Web Push (Fase 4): el navegador manda su PushSubscription al activar las notificaciones
// y la borra al desactivarlas. Requiere sesión: la suscripción es del usuario logueado.
Route::middleware('auth')->group(function () {
    Route::post('/push/subscribe', [PushSubscriptionController::class, 'store'])->name('push.subscribe');
    Route::delete('/push/unsubscribe', [PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');
});

// Cola de acciones cargadas sin conexión: catálogo para el formulario offline y envío.
// Con sesión: el catálogo es del grupo del usuario y la acción se crea a su nombre.
Route::middleware('auth')->group(function () {
    Route::get('/offline/catalogo', [OfflineActionsController::class, 'catalogo'])->name('offline.catalogo');
    Route::post('/offline/acciones', [OfflineActionsController::class, 'store'])->name('offline.acciones');
});

// Cambio de email con DOBLE OPT-IN (2026-09-27): el email es la credencial de login, así que el
// cambio no se aplica cuando se pide — se manda un link a la dirección NUEVA y recién se aplica al
// abrirlo. Público a propósito (se abre desde el mail, quizá sin sesión): la autorización es el token,
// que va hasheado en la base.
Route::get('/email/confirmar/{token}', [EmailChangeController::class, 'show'])
    ->name('tenant.email.confirm');

require __DIR__ . '/auth.php';
