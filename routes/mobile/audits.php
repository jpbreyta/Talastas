<?php

use App\Http\Controllers\Api\AuditController;
use Illuminate\Support\Facades\Route;

/*
 |--------------------------------------------------------------------------
 | Audit Routes
 |--------------------------------------------------------------------------
 |
 | Authenticated users may read JSON audit records. Editors may submit or
 | update assigned institutions; only administrators may delete records.
 |
 */

Route::get('/audits', [AuditController::class, 'index'])
    ->name('audits.index');

Route::middleware('rbac:editor')->group(function (): void {
    Route::post(
        '/institutions/{institution}/audits',
        [AuditController::class, 'store']
    )
        ->whereNumber('institution')
        ->name('audits.store');

    Route::put('/audits/{audit}', [AuditController::class, 'update'])
        ->whereNumber('audit')
        ->name('audits.update');
});

Route::middleware('rbac:admin')->group(function (): void {
    Route::delete('/audits/{audit}', [AuditController::class, 'destroy'])
        ->whereNumber('audit')
        ->name('audits.destroy');
});
