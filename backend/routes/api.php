<?php

use App\Http\Controllers\Api\SystemController;
use Illuminate\Support\Facades\Route;

Route::get('/apariencia', [SystemController::class, 'appearance'])->name('api.appearance');
Route::get('/estado', [SystemController::class, 'status'])->name('api.status');
