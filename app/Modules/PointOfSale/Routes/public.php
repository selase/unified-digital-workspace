<?php

declare(strict_types=1);

use App\Modules\PointOfSale\Http\Controllers\ReceiptController;
use Illuminate\Support\Facades\Route;

Route::get('/pos/{tenant}/receipts/{sale}', [ReceiptController::class, 'public'])
    ->middleware(['signed', 'throttle:60,1'])
    ->name('point-of-sale.receipts.public');
