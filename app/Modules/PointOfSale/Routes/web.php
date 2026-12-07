<?php

declare(strict_types=1);

use App\Modules\PointOfSale\Http\Controllers\HomeController;
use App\Modules\PointOfSale\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('index');
Route::post('/setup', [SettingsController::class, 'setup'])->name('setup');
Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
