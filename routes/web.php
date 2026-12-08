<?php

use App\Http\Controllers\Api\ShopeeAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/api/shopee/auth-url', [ShopeeAuthController::class, 'authUrl'])->middleware('auth:web');
Route::get('/api/shopee/callback', [ShopeeAuthController::class, 'callback']);

Route::get('/', function () {
    return view('welcome');
});
