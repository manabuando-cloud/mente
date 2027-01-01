<?php

use App\Http\Controllers\Auth\GoogleLoginController;
use App\Http\Controllers\Auth\OpenLoginController;
use App\Http\Controllers\CaseController;
use App\Http\Controllers\CaseRatingController;
use App\Http\Controllers\CheckController;
use App\Http\Controllers\ConsultationController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DriveSyncController;
use App\Http\Controllers\MachineController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\ReviewController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [GoogleLoginController::class, 'show'])->name('login');
    Route::get('/auth/google', [GoogleLoginController::class, 'redirect'])->name('auth.google');
    Route::get('/auth/google/callback', [GoogleLoginController::class, 'callback']);
    Route::post('/auth/dev', [GoogleLoginController::class, 'devLogin'])->name('auth.dev');
    Route::post('/auth/open', [OpenLoginController::class, 'store'])->middleware('throttle:10,1')->name('auth.open');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [GoogleLoginController::class, 'logout'])->name('logout');

    Route::get('/', DashboardController::class)->name('dashboard');

    Route::get('/cases/export', [CaseController::class, 'export'])->name('cases.export');
    Route::resource('cases', CaseController::class)->except('destroy');
    Route::post('/cases/{case}/rating', CaseRatingController::class)->name('cases.rate');

    Route::get('/consult', [ConsultationController::class, 'index'])->name('consult.index');
    Route::post('/consult', [ConsultationController::class, 'store'])->middleware('throttle:10,1')->name('consult.store');

    Route::get('/machines', [MachineController::class, 'index'])->name('machines.index');
    Route::post('/machines', [MachineController::class, 'store'])->name('machines.store');

    Route::get('/checks', [CheckController::class, 'index'])->name('checks.index');
    Route::get('/checks/board', [CheckController::class, 'board'])->name('checks.board');
    Route::get('/checks/qr', [CheckController::class, 'qr'])->middleware('admin')->name('checks.qr');
    Route::get('/checks/{machine}', [CheckController::class, 'show'])->name('checks.show');
    Route::post('/checks/{machine}', [CheckController::class, 'store'])->name('checks.store');
    Route::get('/checks/{machine}/history', [CheckController::class, 'history'])->name('checks.history');
    Route::put('/check-results/{result}/resolve', [CheckController::class, 'resolve'])->name('checks.resolve');

    Route::get('/maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
    Route::get('/maintenance/effect', [MaintenanceController::class, 'effect'])->name('maintenance.effect');
    Route::put('/maintenance/downtime/{case}', [MaintenanceController::class, 'downtime'])->name('maintenance.downtime');
    Route::put('/maintenance/follow-ups/{case}', [MaintenanceController::class, 'followUp'])->name('maintenance.follow-up');
    Route::post('/maintenance/plans/{plan}/book', [MaintenanceController::class, 'book'])->name('maintenance.book');
    Route::post('/maintenance/plans/{plan}/done', [MaintenanceController::class, 'done'])->name('maintenance.done');

    Route::middleware('admin')->group(function () {
        Route::get('/checks/{machine}/setup', [CheckController::class, 'setup'])->name('checks.setup');
        Route::put('/checks/{machine}/setup', [CheckController::class, 'saveSetup'])->name('checks.setup.save');
        Route::post('/maintenance/plans', [MaintenanceController::class, 'store'])->name('maintenance.store');
        Route::post('/maintenance/plans/adopt', [MaintenanceController::class, 'adopt'])->name('maintenance.adopt');
        Route::put('/maintenance/plans/{plan}', [MaintenanceController::class, 'update'])->name('maintenance.update');
        Route::delete('/maintenance/plans/{plan}', [MaintenanceController::class, 'destroy'])->name('maintenance.destroy');

        Route::delete('/cases/{case}', [CaseController::class, 'destroy'])->name('cases.destroy');
        Route::put('/machines/{machine}', [MachineController::class, 'update'])->name('machines.update');

        Route::get('/review', [ReviewController::class, 'index'])->name('review.index');
        Route::post('/review/bulk', [ReviewController::class, 'bulk'])->name('review.bulk');
        Route::post('/review/{case}', [ReviewController::class, 'decide'])->name('review.decide');

        Route::get('/drive', [DriveSyncController::class, 'index'])->name('drive.index');
        Route::post('/drive/run', [DriveSyncController::class, 'run'])->name('drive.run');
        Route::post('/drive/resolve', [DriveSyncController::class, 'resolve'])->name('drive.resolve');
        Route::post('/drive/quote-assign', [DriveSyncController::class, 'assignQuote'])->name('drive.quote-assign');
        Route::post('/drive/vendor-folders/sync', [DriveSyncController::class, 'syncVendorFolders'])->name('drive.vendor-sync');
        Route::put('/drive/vendor-folders/{folder}', [DriveSyncController::class, 'updateVendorFolder'])->name('drive.vendor-update');
    });
});
