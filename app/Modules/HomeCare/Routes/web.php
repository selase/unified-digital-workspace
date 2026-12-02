<?php

declare(strict_types=1);

use App\Modules\HomeCare\Http\Controllers\AssessmentController;
use App\Modules\HomeCare\Http\Controllers\BillingController;
use App\Modules\HomeCare\Http\Controllers\CaregiverVisitController;
use App\Modules\HomeCare\Http\Controllers\CarePlanController;
use App\Modules\HomeCare\Http\Controllers\ClientController;
use App\Modules\HomeCare\Http\Controllers\ClientImportController;
use App\Modules\HomeCare\Http\Controllers\ClientScheduleController;
use App\Modules\HomeCare\Http\Controllers\ScheduleController;
use App\Modules\HomeCare\Http\Controllers\ScheduleSetupController;
use App\Modules\HomeCare\Http\Controllers\VisitController;
use App\Modules\HomeCare\Http\Controllers\VisitReviewController;
use App\Modules\HomeCare\Http\Controllers\VisitTemplateController;
use Illuminate\Support\Facades\Route;

Route::get('/', [ClientController::class, 'index'])->name('index');
Route::get('/clients/import', [ClientImportController::class, 'index'])->name('clients.import');
Route::get('/clients/import/template', [ClientImportController::class, 'template'])->name('clients.import.template');
Route::post('/clients/import/preview', [ClientImportController::class, 'preview'])->name('clients.import.preview');
Route::post('/clients/import/commit', [ClientImportController::class, 'commit'])->name('clients.import.commit');
Route::post('/clients', [ClientController::class, 'store'])->name('clients.store');
Route::get('/clients/{client}', [ClientController::class, 'show'])->name('clients.show');
Route::put('/clients/{client}', [ClientController::class, 'update'])->name('clients.update');
Route::post('/clients/{client}/status', [ClientController::class, 'status'])->name('clients.status');
Route::post('/clients/{client}/contacts', [ClientController::class, 'addContact'])->name('clients.contacts.store');
Route::delete('/clients/{client}/contacts/{contact}', [ClientController::class, 'removeContact'])->name('clients.contacts.destroy');

Route::post('/clients/{client}/assessments', [AssessmentController::class, 'start'])->name('assessments.start');
Route::put('/assessments/{assessment}', [AssessmentController::class, 'save'])->name('assessments.save');
Route::post('/assessments/{assessment}/finalise', [AssessmentController::class, 'finalise'])->name('assessments.finalise');

Route::post('/clients/{client}/plans', [CarePlanController::class, 'draft'])->name('plans.draft');
Route::put('/plans/{plan}', [CarePlanController::class, 'update'])->name('plans.update');
Route::post('/plans/{plan}/tasks', [CarePlanController::class, 'addTask'])->name('plans.tasks.store');
Route::delete('/plans/{plan}/tasks/{task}', [CarePlanController::class, 'removeTask'])->name('plans.tasks.destroy');
Route::post('/plans/{plan}/approve', [CarePlanController::class, 'approve'])->name('plans.approve');

Route::get('/schedule/setup', [ScheduleSetupController::class, 'index'])->name('schedule.setup');
Route::post('/schedule/setup', [ScheduleSetupController::class, 'save'])->name('schedule.setup.save');
Route::delete('/schedule/setup/{kind}/{uuid}', [ScheduleSetupController::class, 'destroy'])->name('schedule.setup.destroy');

Route::post('/clients/{client}/templates', [VisitTemplateController::class, 'store'])->name('clients.templates.store');
Route::put('/templates/{template}', [VisitTemplateController::class, 'update'])->name('templates.update');
Route::delete('/templates/{template}', [VisitTemplateController::class, 'destroy'])->name('templates.destroy');

Route::post('/clients/{client}/visits', [VisitController::class, 'store'])->name('visits.store');
Route::post('/visits/{visit}/reschedule', [VisitController::class, 'reschedule'])->name('visits.reschedule');
Route::post('/visits/{visit}/cancel', [VisitController::class, 'cancel'])->name('visits.cancel');
Route::post('/visits/{visit}/reopen', [VisitController::class, 'reopen'])->name('visits.reopen');
Route::post('/visits/{visit}/assign', [VisitController::class, 'assign'])->name('visits.assign');
Route::post('/visits/{visit}/unassign', [VisitController::class, 'unassign'])->name('visits.unassign');

Route::get('/schedule', [ScheduleController::class, 'board'])->name('schedule.board');
Route::get('/schedule/open', [ScheduleController::class, 'open'])->name('schedule.open');
Route::get('/schedule/visits/{visit}', [ScheduleController::class, 'show'])->name('schedule.visit');
Route::post('/clients/{client}/scheduling', [ClientScheduleController::class, 'preferences'])->name('clients.scheduling');

Route::get('/my-visits', [CaregiverVisitController::class, 'today'])->name('my.today');
Route::get('/my-visits/history', [CaregiverVisitController::class, 'history'])->name('my.history');
Route::get('/my-visits/visits/{visit}', [CaregiverVisitController::class, 'visit'])->name('my.visit');
Route::get('/my-visits/token', [CaregiverVisitController::class, 'token'])->name('my.token');
Route::get('/my-visits/sw.js', [CaregiverVisitController::class, 'serviceWorker'])->name('my.sw');
Route::post('/my-visits/sync', [CaregiverVisitController::class, 'sync'])->name('my.sync');

Route::get('/visits/review', [VisitReviewController::class, 'index'])->name('review.index');
Route::get('/visits/review/{visit}', [VisitReviewController::class, 'show'])->name('review.show');
Route::post('/visits/review/{visit}/approve', [VisitReviewController::class, 'approve'])->name('review.approve');
Route::post('/visits/review/{visit}/adjust', [VisitReviewController::class, 'adjust'])->name('review.adjust');
Route::post('/visits/review/{visit}/reject', [VisitReviewController::class, 'reject'])->name('review.reject');
Route::post('/visits/review/{visit}/reopen', [VisitReviewController::class, 'reopen'])->name('review.reopen');
Route::post('/visits/review/{visit}/manual', [VisitReviewController::class, 'manual'])->name('review.manual');
Route::post('/incidents/{incident}/acknowledge', [VisitReviewController::class, 'acknowledgeIncident'])->name('incidents.acknowledge');
Route::post('/incidents/{incident}/close', [VisitReviewController::class, 'closeIncident'])->name('incidents.close');

Route::get('/billing', [BillingController::class, 'index'])->name('billing.index');
Route::post('/billing/drafts', [BillingController::class, 'drafts'])->name('billing.drafts');
Route::get('/billing/rates', [BillingController::class, 'rates'])->name('billing.rates');
Route::post('/billing/rates', [BillingController::class, 'storeRate'])->name('billing.rates.store');
Route::post('/billing/rates/{rate}/toggle', [BillingController::class, 'toggleRate'])->name('billing.rates.toggle');
Route::post('/billing/settings', [BillingController::class, 'saveSettings'])->name('billing.settings');
Route::post('/clients/{client}/billing', [BillingController::class, 'savePayer'])->name('clients.billing');
