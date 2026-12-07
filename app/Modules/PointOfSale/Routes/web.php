<?php

declare(strict_types=1);

use App\Modules\PointOfSale\Http\Controllers\CategoryController;
use App\Modules\PointOfSale\Http\Controllers\HomeController;
use App\Modules\PointOfSale\Http\Controllers\ItemController;
use App\Modules\PointOfSale\Http\Controllers\ReceiptController;
use App\Modules\PointOfSale\Http\Controllers\RegisterController;
use App\Modules\PointOfSale\Http\Controllers\ReportController;
use App\Modules\PointOfSale\Http\Controllers\SaleController;
use App\Modules\PointOfSale\Http\Controllers\SellController;
use App\Modules\PointOfSale\Http\Controllers\SettingsController;
use App\Modules\PointOfSale\Http\Controllers\ShiftController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('index');
Route::post('/setup', [SettingsController::class, 'setup'])->name('setup');
Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
Route::post('/settings/pin', [SettingsController::class, 'pin'])->name('settings.pin');

Route::get('/registers', [RegisterController::class, 'index'])->name('registers.index');
Route::post('/registers', [RegisterController::class, 'store'])->name('registers.store');
Route::put('/registers/{register}', [RegisterController::class, 'update'])->name('registers.update');

Route::get('/items', [ItemController::class, 'index'])->name('items.index');
Route::get('/items/create', [ItemController::class, 'create'])->name('items.create');
Route::post('/items', [ItemController::class, 'store'])->name('items.store');
Route::get('/items/{item}/edit', [ItemController::class, 'edit'])->name('items.edit');
Route::put('/items/{item}', [ItemController::class, 'update'])->name('items.update');

Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');

Route::get('/shifts', [ShiftController::class, 'index'])->name('shifts.index');
Route::post('/shifts', [ShiftController::class, 'store'])->name('shifts.store');
Route::get('/shifts/{shift}', [ShiftController::class, 'show'])->name('shifts.show');
Route::post('/shifts/{shift}/cash', [ShiftController::class, 'cash'])->name('shifts.cash');
Route::post('/shifts/{shift}/close', [ShiftController::class, 'close'])->name('shifts.close');

Route::get('/sales', [SaleController::class, 'index'])->name('sales.index');
Route::post('/sales', [SaleController::class, 'store'])->name('sales.store');
Route::post('/sales/momo', [SaleController::class, 'startMomo'])->name('sales.momo');
Route::get('/sales/{sale}/status', [SaleController::class, 'status'])->name('sales.status');
Route::post('/sales/{sale}/pay', [SaleController::class, 'payPending'])->name('sales.pay');
Route::post('/sales/{sale}/cancel', [SaleController::class, 'cancel'])->name('sales.cancel');
Route::get('/sales/{sale}', [SaleController::class, 'show'])->name('sales.show');
Route::post('/sales/{sale}/void', [SaleController::class, 'void'])->name('sales.void');
Route::post('/sales/{sale}/refund', [SaleController::class, 'refund'])->name('sales.refund');
Route::post('/shifts/{shift}/approve', [ShiftController::class, 'approve'])->name('shifts.approve');

Route::prefix('sell')->name('sell.')->group(function (): void {
    Route::get('/', [SellController::class, 'index'])->name('index');
    Route::get('/search', [SellController::class, 'search'])->name('search');
    Route::get('/barcode/{code}', [SellController::class, 'barcode'])->name('barcode');
    Route::post('/quote', [SellController::class, 'quote'])->name('quote');
    Route::post('/complete', [SaleController::class, 'store'])->name('complete');
    Route::post('/momo', [SaleController::class, 'startMomo'])->name('momo');
    Route::get('/momo/{sale}', [SaleController::class, 'status'])->name('momo.status');
    Route::get('/held', [SellController::class, 'heldIndex'])->name('held');
    Route::post('/held', [SellController::class, 'hold'])->name('held.store');
    Route::delete('/held/{held}', [SellController::class, 'take'])->name('held.take');
});

Route::get('/receipts/{sale}/print', [ReceiptController::class, 'print'])->name('receipts.print');
Route::post('/receipts/{sale}/email', [ReceiptController::class, 'email'])->name('receipts.email');
Route::post('/receipts/{sale}/sms', [ReceiptController::class, 'sms'])->name('receipts.sms');
Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
