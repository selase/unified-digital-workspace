<?php

declare(strict_types=1);

use App\Modules\PointOfSale\Http\Controllers\HomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('index');
