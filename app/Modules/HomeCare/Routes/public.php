<?php

declare(strict_types=1);

use App\Modules\HomeCare\Http\Controllers\FamilyPortalController;
use Illuminate\Support\Facades\Route;

Route::middleware(['throttle:20,1'])->prefix('/family/{tenant}')->group(function (): void {
    Route::get('/', [FamilyPortalController::class, 'login'])->name('home-care.family.login');
    Route::post('/', [FamilyPortalController::class, 'sendLink'])->name('home-care.family.send');
    Route::get('/enter/{contact}', [FamilyPortalController::class, 'enter'])->middleware('signed')->name('home-care.family.enter');
    Route::get('/me', [FamilyPortalController::class, 'me'])->name('home-care.family.me');
    Route::post('/logout', [FamilyPortalController::class, 'logout'])->name('home-care.family.logout');
});
