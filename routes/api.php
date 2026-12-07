<?php

use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\FeeConfigController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PricingCalculatorController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ShopeeAuthController;
use App\Http\Controllers\Api\ShopeeWebhookController;
use Illuminate\Support\Facades\Route;

// Public authentication, first-time owner setup, password reset, branding preview, & Shopee callback/webhook routes
Route::get('/brand-preview', [ShopeeAuthController::class, 'logo']);
Route::get('/setup/status', [AuthController::class, 'setupStatus']);
Route::post('/setup/owner', [AuthController::class, 'setupOwner'])->middleware('throttle:10,1');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
Route::get('/shopee/callback', [ShopeeAuthController::class, 'callback']);
Route::post('/webhooks/shopee', [ShopeeWebhookController::class, 'handle']);

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'me']);
    Route::patch('/user/credentials', [AuthController::class, 'updateCredentials']);

    // Dashboard
    Route::get('/dashboard', [DashboardController::class, 'index']);

    // Products, HPP & Stock/Price Sync
    Route::get('/products', [ProductController::class, 'index']);
    Route::post('/products/sync', [ProductController::class, 'sync']);
    Route::patch('/variants/{variant}/hpp', [ProductController::class, 'updateHpp']);
    Route::patch('/variants/{variant}/stock', [ProductController::class, 'updateStock']);
    Route::patch('/variants/{variant}/price', [ProductController::class, 'updatePrice']);
    Route::patch('/variants/{variant}/fee-schema', [ProductController::class, 'updateFeeSchema']);
    Route::patch('/variants/{variant}/pricing', [ProductController::class, 'applyCalculatedPricing']);

    // Pricing Calculator
    Route::get('/pricing-calculator', [PricingCalculatorController::class, 'index']);
    Route::post('/pricing-calculator/calculate', [PricingCalculatorController::class, 'calculate']);

    // Orders & Logistics
    Route::get('/orders', [OrderController::class, 'index']);
    Route::post('/orders/sync', [OrderController::class, 'sync']);
    Route::get('/orders/{order}', [OrderController::class, 'show']);
    Route::patch('/orders/{order}/internal-status', [OrderController::class, 'updateInternalStatus']);
    Route::post('/orders/{order}/ship', [OrderController::class, 'ship']);
    Route::get('/orders/{order}/shipping-label', [OrderController::class, 'shippingLabel']);

    // Strategy Analytics
    Route::get('/analytics/strategy', [AnalyticsController::class, 'strategy']);

    // Operational Expenses
    Route::get('/expenses', [ExpenseController::class, 'index']);
    Route::post('/expenses', [ExpenseController::class, 'store']);
    Route::delete('/expenses/{expense}', [ExpenseController::class, 'destroy']);

    // Fee Configs & Drift Alerts
    Route::get('/fee-configs', [FeeConfigController::class, 'index']);
    Route::post('/fee-configs', [FeeConfigController::class, 'store']);
    Route::put('/fee-configs/{feeConfig}', [FeeConfigController::class, 'update']);
    Route::post('/fee-configs/detect-drift', [FeeConfigController::class, 'detectDrift']);
    Route::post('/fee-drift-alerts/{alert}/apply', [FeeConfigController::class, 'applyDriftAlert']);
    Route::post('/fee-drift-alerts/{alert}/dismiss', [FeeConfigController::class, 'dismissDriftAlert']);

    // Shopee Shop OAuth & Connection Status
    Route::get('/shopee/status', [ShopeeAuthController::class, 'status']);
    Route::get('/shopee/auth-url', [ShopeeAuthController::class, 'authUrl']);
    Route::post('/shopee/refresh-token', [ShopeeAuthController::class, 'refreshToken']);
    Route::get('/shopee/logo', [ShopeeAuthController::class, 'logo']);
    Route::post('/shopee/logo', [ShopeeAuthController::class, 'updateLogo']);
    Route::delete('/shopee/logo', [ShopeeAuthController::class, 'destroyLogo']);
});
