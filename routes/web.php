<?php

use App\Http\Controllers\CalendarController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EventContextController;
use App\Http\Controllers\KitchenController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\Manage\AreaManagementController;
use App\Http\Controllers\Manage\ManagerAreaController;
use App\Http\Controllers\Manage\ShiftManagementController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderSummaryController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\PosTelemetryController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\StatementController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplyAttachmentController;
use App\Http\Controllers\SupplyController;
use App\Http\Controllers\TillController;
use App\Support\Registration;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canRegister' => Registration::isOpen(),
    ]);
})->name('home');

// PWA manifest, dynamic so the app name stays a single config value.
Route::get('manifest.webmanifest', function () {
    return response()->json([
        'name' => config('app.name'),
        'short_name' => config('app.name'),
        'description' => 'Turni e volontari per sagre e feste.',
        'start_url' => '/me',
        'display' => 'standalone',
        'background_color' => '#18181b',
        'theme_color' => '#18181b',
        'lang' => 'it',
        'icons' => [
            ['src' => '/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
            ['src' => '/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
        ],
    ], 200, ['Content-Type' => 'application/manifest+json']);
})->name('pwa.manifest');

// Legal pages (ADR-010, step 8): the privacy notice for volunteers, and on
// Fieste SaaS the terms and the data processing agreement, which an
// organizer accepts for the association.
Route::get('informativa', [LegalController::class, 'privacy'])->name('privacy.show');
Route::get('join/{token}/informativa', [LegalController::class, 'joinPrivacy'])->name('privacy.join');
Route::get('termini', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('accordo-trattamento', [LegalController::class, 'dataProcessing'])->name('legal.dpa');
Route::middleware(['auth', 'organizer'])->group(function () {
    Route::get('termini/accetta', [LegalController::class, 'acceptance'])->name('legal.accept');
    Route::post('termini/accetta', [LegalController::class, 'accept'])->name('legal.accept.store');
});

Route::get('dashboard', DashboardController::class)
    ->middleware(['auth', 'verified', 'organizer'])->name('dashboard');

// The organizer's calendar, scoped to the current event (D20).
Route::get('calendar', CalendarController::class)
    ->middleware(['auth', 'organizer'])->name('calendar');

// Gestione aree of the current event (D20): organizer defines areas + managers.
Route::get('manage/areas', AreaManagementController::class)
    ->middleware(['auth', 'organizer'])->name('manage.areas');

// Organization-wide settings (organizer only).
Route::middleware(['auth', 'organizer'])->group(function () {
    Route::get('organization', [OrganizationController::class, 'edit'])->name('organization.edit');
    Route::put('organization', [OrganizationController::class, 'update'])->name('organization.update');
    Route::post('organization/test-notification', [OrganizationController::class, 'sendTest'])
        ->name('organization.test-notification');
});

// The statement of the current event (step 4.6): what came in, what went
// out, the balance; from the modules enabled on the event.
Route::middleware(['auth', 'organizer'])->group(function () {
    Route::get('rendiconto', [StatementController::class, 'show'])->name('statement.show');
    Route::get('rendiconto/csv', [StatementController::class, 'csv'])->name('statement.csv');
    Route::get('rendiconto/pdf', [StatementController::class, 'pdf'])->name('statement.pdf');
});

// Switch the current event (D20).
Route::post('current-event', [EventContextController::class, 'update'])
    ->middleware('auth')->name('current-event.update');

// Gestione turni (D20): organizer or area manager, scoped to the current event.
Route::get('manage/shifts', ShiftManagementController::class)
    ->middleware(['auth', 'staff', 'module:shifts'])->name('manage.shifts');

// Forniture module (first vertical module, D21): organizer or area manager,
// scoped to the current event and the areas the person runs.
Route::middleware(['auth', 'staff', 'module:supplies'])->group(function () {
    Route::get('forniture', [SupplyController::class, 'index'])->name('supplies.index');
    Route::post('supplies', [SupplyController::class, 'store'])->name('supplies.store');
    Route::put('supplies/{supply}', [SupplyController::class, 'update'])->name('supplies.update');
    Route::delete('supplies/{supply}', [SupplyController::class, 'destroy'])->name('supplies.destroy');
    Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
    Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
    Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy'])->name('suppliers.destroy');

    Route::post('supplies/{supply}/attachments', [SupplyAttachmentController::class, 'store'])->name('supply-attachments.store');
    Route::get('supply-attachments/{attachment}', [SupplyAttachmentController::class, 'download'])->name('supply-attachments.download');
    Route::delete('supply-attachments/{attachment}', [SupplyAttachmentController::class, 'destroy'])->name('supply-attachments.destroy');
});

// Ordini/Cassa module (D21) — slice A. The till (POS) is open to any staff;
// the listino is the organizer's setup.
Route::middleware(['auth', 'staff', 'module:orders'])->group(function () {
    Route::get('cassa', [OrderController::class, 'index'])->name('orders.index');
    Route::post('orders', [OrderController::class, 'store'])->name('orders.store');
    Route::put('orders/{order}', [OrderController::class, 'update'])->name('orders.update');

    // Comande / KDS: the kitchen screen, scoped to the areas the person runs.
    Route::get('comande', [KitchenController::class, 'index'])->name('kitchen.index');
    Route::put('order-items/{item}', [KitchenController::class, 'update'])->name('kitchen.update');

    // Points of sale: configured by the responsabile of the till's area.
    Route::post('tills', [TillController::class, 'store'])->name('tills.store');
    Route::put('tills/{till}', [TillController::class, 'update'])->name('tills.update');
    Route::delete('tills/{till}', [TillController::class, 'destroy'])->name('tills.destroy');
    Route::put('tills/{till}/menu', [TillController::class, 'updateMenu'])->name('tills.menu');
    Route::post('current-till', [TillController::class, 'select'])->name('tills.select');

    // How the till and the kitchen screen reach the server (step 3.2): the
    // browser's counts, sent when the network is back and at the next page
    // load. Throttled: a device sends at most once every few minutes.
    Route::post('telemetry/pos', [PosTelemetryController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('telemetry.pos');
});
Route::middleware(['auth', 'organizer', 'module:orders'])->group(function () {
    // What the till took, per serata and per till (step 4.4).
    Route::get('cassa/riepilogo', OrderSummaryController::class)->name('orders.summary');
    // The same counts per event, for the decision on an offline till (D31).
    Route::get('cassa/connessione.csv', [PosTelemetryController::class, 'export'])->name('telemetry.export');
    Route::post('products', [ProductController::class, 'store'])->name('products.store');
    Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
    Route::delete('products/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
});

// Area-manager pages (D19): the same sidebar shell as the organizer, scoped
// to the areas the person runs. Read views for now — editing stays on /me.
Route::middleware(['auth', 'manager'])->prefix('manage')->name('manage.')->group(function () {
    Route::get('overview', [ManagerAreaController::class, 'overview'])->name('overview');
    Route::get('calendar', [ManagerAreaController::class, 'calendar'])->name('calendar');
    Route::get('people', [ManagerAreaController::class, 'people'])->name('people');
    Route::get('people/{person}/contact', [ManagerAreaController::class, 'contact'])->name('people.contact');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
require __DIR__.'/volunteer.php';
require __DIR__.'/manage.php';
