<?php

declare(strict_types=1);

use App\Modules\Payroll\Http\Controllers\PayrollExportController;
use App\Modules\Payroll\Http\Controllers\PayrollRunController;
use App\Modules\Payroll\Http\Controllers\PayrollSetupController;
use App\Modules\Payroll\Http\Controllers\PayrollStatutoryController;
use App\Modules\Payroll\Http\Controllers\PayslipController;
use Illuminate\Support\Facades\Route;

Route::get('/', [PayrollRunController::class, 'index'])->name('index');
Route::post('/runs', [PayrollRunController::class, 'store'])->name('runs.store');
Route::get('/runs/{run}', [PayrollRunController::class, 'show'])->name('runs.show');
Route::post('/runs/{run}/calculate', [PayrollRunController::class, 'calculate'])->name('runs.calculate');
Route::post('/runs/{run}/approve', [PayrollRunController::class, 'approve'])->name('runs.approve');
Route::post('/runs/{run}/lock', [PayrollRunController::class, 'lock'])->name('runs.lock');
Route::post('/runs/{run}/pay', [PayrollRunController::class, 'pay'])->name('runs.pay');
Route::post('/runs/{run}/cancel', [PayrollRunController::class, 'cancel'])->name('runs.cancel');
Route::post('/runs/{run}/adjustment-run', [PayrollRunController::class, 'adjustmentRun'])->name('runs.adjustment-run');
Route::post('/runs/{run}/adjustments', [PayrollRunController::class, 'addAdjustment'])->name('runs.adjustments.store');
Route::delete('/runs/{run}/adjustments/{adjustment}', [PayrollRunController::class, 'removeAdjustment'])->name('runs.adjustments.destroy');

Route::post('/runs/{run}/ledger', [PayrollRunController::class, 'postLedger'])->name('runs.ledger');
Route::get('/runs/{run}/export/payments', [PayrollExportController::class, 'payments'])->name('runs.export.payments');
Route::get('/runs/{run}/export/register', [PayrollExportController::class, 'register'])->name('runs.export.register');
Route::get('/runs/{run}/export/provider', [PayrollExportController::class, 'provider'])->name('runs.export.provider');
Route::post('/runs/{run}/payslip-emails', [PayrollRunController::class, 'emailPayslips'])->name('runs.payslip-emails');

Route::get('/runs/{run}/payslips/{line}', [PayslipController::class, 'show'])->name('payslips.show');
Route::get('/runs/{run}/payslips/{line}/pdf', [PayslipController::class, 'pdf'])->name('payslips.pdf');
Route::get('/my-payslips', [PayslipController::class, 'mine'])->name('payslips.mine');

Route::get('/setup', [PayrollSetupController::class, 'index'])->name('setup.index');
Route::post('/setup/groups', [PayrollSetupController::class, 'storeGroup'])->name('setup.groups.store');
Route::put('/setup/groups/{group}', [PayrollSetupController::class, 'updateGroup'])->name('setup.groups.update');
Route::post('/setup/items', [PayrollSetupController::class, 'storeItem'])->name('setup.items.store');
Route::put('/setup/items/{item}', [PayrollSetupController::class, 'updateItem'])->name('setup.items.update');
Route::post('/setup/ledger', [PayrollSetupController::class, 'saveLedger'])->name('setup.ledger.save');
Route::post('/setup/payslip-emails', [PayrollSetupController::class, 'savePayslipEmails'])->name('setup.payslip-emails');
Route::post('/setup/profiles', [PayrollSetupController::class, 'saveProfile'])->name('setup.profiles.save');

Route::post('/setup/tax-tables', [PayrollStatutoryController::class, 'storeTable'])->name('setup.tax-tables.store');
Route::post('/setup/tax-tables/{table}/toggle', [PayrollStatutoryController::class, 'toggleTable'])->name('setup.tax-tables.toggle');
Route::delete('/setup/tax-tables/{table}', [PayrollStatutoryController::class, 'destroyTable'])->name('setup.tax-tables.destroy');
Route::post('/setup/contributions', [PayrollStatutoryController::class, 'storeRule'])->name('setup.contributions.store');
Route::post('/setup/contributions/{rule}/toggle', [PayrollStatutoryController::class, 'toggleRule'])->name('setup.contributions.toggle');
Route::delete('/setup/contributions/{rule}', [PayrollStatutoryController::class, 'destroyRule'])->name('setup.contributions.destroy');
Route::post('/setup/ghana-preset', [PayrollStatutoryController::class, 'ghanaPreset'])->name('setup.ghana-preset');
