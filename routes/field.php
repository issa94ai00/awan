<?php

/*
 * Field-app routes added for the visits module (ERP-19 to ERP-25). Required
 * from inside the `api/v1/field` group in routes/api.php, so the prefix, auth
 * and `field_gate` middleware apply.
 */

use App\Http\Controllers\Api\Field\FieldApprovalController;
use App\Http\Controllers\Api\Field\FieldCollectionController;
use App\Http\Controllers\Api\Field\FieldLocationController;
use App\Http\Controllers\Api\Field\FieldReturnController;
use App\Http\Controllers\Api\Field\FieldTeamController;
use App\Http\Controllers\Api\Field\FieldVisitController;
use Illuminate\Support\Facades\Route;

// ERP-19: visits and routes
Route::get('/visits', [FieldVisitController::class, 'index'])->name('api.field.visits.index');
Route::post('/visits', [FieldVisitController::class, 'store'])->name('api.field.visits.store');
Route::post('/visits/{visit}/check-in', [FieldVisitController::class, 'checkIn'])->whereNumber('visit')->name('api.field.visits.check-in');
Route::post('/visits/{visit}/check-out', [FieldVisitController::class, 'checkOut'])->whereNumber('visit')->name('api.field.visits.check-out');
Route::post('/visits/{visit}/skip', [FieldVisitController::class, 'skip'])->whereNumber('visit')->name('api.field.visits.skip');
Route::post('/visits/{visit}/photos', [FieldVisitController::class, 'addPhoto'])->whereNumber('visit')->name('api.field.visits.photos');
Route::get('/routes', [FieldVisitController::class, 'routes'])->name('api.field.routes.index');
Route::post('/routes', [FieldVisitController::class, 'storeRoute'])->middleware('permission:field.team.view')->name('api.field.routes.store');

// ERP-20: new-customer approval
Route::middleware('permission:field.approvals.manage')->group(function () {
    Route::get('/approvals/customers', [FieldApprovalController::class, 'pending'])->name('api.field.approvals.index');
    Route::post('/approvals/customers/{customer}/approve', [FieldApprovalController::class, 'approve'])->whereNumber('customer')->name('api.field.approvals.approve');
    Route::post('/approvals/customers/{customer}/reject', [FieldApprovalController::class, 'reject'])->whereNumber('customer')->name('api.field.approvals.reject');
});

// ERP-21: field returns as credit-note requests
Route::get('/returns', [FieldReturnController::class, 'index'])->name('api.field.returns.index');
Route::post('/returns', [FieldReturnController::class, 'store'])->name('api.field.returns.store');
Route::middleware('permission:field.returns.review')->group(function () {
    Route::post('/returns/{returnRequest}/approve', [FieldReturnController::class, 'approve'])->whereNumber('returnRequest')->name('api.field.returns.approve');
    Route::post('/returns/{returnRequest}/reject', [FieldReturnController::class, 'reject'])->whereNumber('returnRequest')->name('api.field.returns.reject');
});

// ERP-22: consented location trail
Route::post('/location/consent', [FieldLocationController::class, 'consent'])->name('api.field.location.consent');
Route::post('/location', [FieldLocationController::class, 'store'])->name('api.field.location.store');
Route::get('/location/{employee}', [FieldLocationController::class, 'trail'])->whereNumber('employee')->middleware('permission:field.team.view')->name('api.field.location.trail');

// ERP-23: team screen and remote sign-out
Route::middleware('permission:field.team.view')->group(function () {
    Route::get('/team', [FieldTeamController::class, 'index'])->name('api.field.team.index');
    Route::post('/team/{employee}/revoke-sessions', [FieldTeamController::class, 'revokeSessions'])->whereNumber('employee')->name('api.field.team.revoke');
});

// Print tracking: any seller or collector who printed an invoice reports it.
Route::post('/invoices/{invoice}/printed', [FieldCollectionController::class, 'printed'])->whereNumber('invoice')->middleware('permission:sales.view|field.collect')->name('api.field.invoices.printed');

// ERP-25: collector and driver
Route::middleware('permission:field.collect')->group(function () {
    Route::get('/collections/outstanding', [FieldCollectionController::class, 'outstanding'])->name('api.field.collections.outstanding');
    Route::get('/collections/customers/{customer}/account', [FieldCollectionController::class, 'account'])->whereNumber('customer')->name('api.field.collections.account');
    Route::post('/collections', [FieldCollectionController::class, 'collect'])->name('api.field.collections.store');
});
Route::post('/orders/{salesOrder}/proof-of-delivery', [FieldCollectionController::class, 'proof'])->whereNumber('salesOrder')->middleware('permission:field.deliver')->name('api.field.orders.proof');
