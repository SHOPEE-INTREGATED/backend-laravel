<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShopeeShop;
use App\Models\ShopFeeConfig;
use App\Models\SyncLog;
use App\Models\WebhookEvent;
use App\Services\Shopee\ActiveShopResolver;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeSyncService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class ShopeeAuthController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
        private readonly ShopeeClient $shopeeClient,
        private readonly ShopeeSyncService $syncService,
    ) {}

    public function status(): JsonResponse
    {
        $shop = $this->shopResolver->resolve();

        return response()->json([
            'is_configured' => $this->shopeeClient->isConfigured(),
            'is_sandbox' => (bool) config('shopee.is_sandbox'),
            'redirect_uri' => config('shopee.redirect_uri'),
            'webhook_url' => config('shopee.webhook_url'),
            'shop' => [
                'id' => $shop->id,
                'shop_id' => $shop->shop_id,
                'shop_name' => $shop->shop_name,
                'region' => $shop->region,
                'status' => $shop->status,
                'is_sandbox' => $shop->is_sandbox,
                'token_expires_at' => $shop->token_expires_at,
                'refresh_token_expires_at' => $shop->refresh_token_expires_at,
                'auth_expires_at' => $shop->auth_expires_at,
                'last_synced_at' => $shop->last_synced_at,
            ],
            'recent_sync_logs' => SyncLog::query()
                ->where('shopee_shop_id', $shop->id)
                ->latest('id')
                ->limit(10)
                ->get(),
            'recent_webhooks' => WebhookEvent::query()
                ->where('shopee_shop_id', $shop->shop_id)
                ->latest('id')
                ->limit(10)
                ->get(['id', 'shopee_shop_id', 'event_code', 'event_name', 'order_sn', 'status', 'error_message', 'received_at', 'processed_at']),
        ]);
    }

    public function authUrl(): JsonResponse
    {
        try {
            $authUrl = $this->shopeeClient->buildAuthUrl();
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage(), $e);
        }

        return response()->json([
            'auth_url' => $authUrl,
        ]);
    }

    public function callback(Request $request): RedirectResponse
    {
        $code = (string) $request->query('code', '');
        $shopId = (int) $request->query('shop_id', 0);
        $frontendUrl = rtrim((string) config('shopee.frontend_url'), '/');

        if ($code === '' || $shopId <= 0) {
            return redirect()->away($frontendUrl.'/settings?shopee=error&reason=missing_params');
        }

        try {
            $tokenData = $this->shopeeClient->exchangeCodeForToken($code, $shopId);
        } catch (Throwable) {
            return redirect()->away($frontendUrl.'/settings?shopee=error&reason=token_exchange_failed');
        }

        $shop = ShopeeShop::query()->updateOrCreate(
            ['shop_id' => $shopId],
            [
                'shop_name' => 'Shopee Shop #'.$shopId,
                'status' => 'connected',
                'is_sandbox' => (bool) config('shopee.is_sandbox'),
                'access_token' => $tokenData['access_token'],
                'refresh_token' => $tokenData['refresh_token'],
                'token_expires_at' => now()->addSeconds((int) ($tokenData['expire_in'] ?? 14400)),
                'refresh_token_expires_at' => now()->addDays(30),
                'auth_expires_at' => now()->addDays(365),
            ]
        );

        try {
            $info = $this->shopeeClient->getShopInfo($shop);
            $shop->update([
                'shop_name' => $info['shop_name'] ?? $shop->shop_name,
                'region' => $info['region'] ?? 'ID',
                'raw_shop_info' => $info,
            ]);
        } catch (\Throwable) {
            // Keep basic shop record even if get_shop_info transiently fails
        }

        $this->ensureDefaultFeeConfig($shop);

        $syncedCount = 0;
        $syncedOrders = 0;
        $syncWarning = false;
        try {
            $syncedCount = $this->syncService->syncProducts($shop);
        } catch (Throwable) {
            $syncWarning = true;
        }

        try {
            $syncedOrders = $this->syncService->syncOrders(
                $shop,
                Carbon::now('Asia/Jakarta')->subDays(14),
                Carbon::now('Asia/Jakarta'),
            );
        } catch (Throwable) {
            // Keep initial connection smooth; orders can still be synced via Sync Order or scheduler
        }

        $query = http_build_query(array_filter([
            'shopee' => 'connected',
            'synced_products' => $syncedCount,
            'synced_orders' => $syncedOrders > 0 ? $syncedOrders : null,
            'sync_warning' => $syncWarning ? 1 : null,
        ], static fn ($value) => $value !== null));

        return redirect()->away($frontendUrl.'/settings?'.$query);
    }

    private function ensureDefaultFeeConfig(ShopeeShop $shop): void
    {
        if (ShopFeeConfig::query()->where('shopee_shop_id', $shop->id)->exists()) {
            return;
        }

        ShopFeeConfig::query()->create([
            'shopee_shop_id' => $shop->id,
            'name' => 'Skema Potongan Shopee',
            'is_default' => true,
            'is_active' => true,
            'commission_rate' => 0,
            'service_fee_rate' => 0,
            'transaction_fee_rate' => 0,
            'ads_buffer_rate' => 0,
            'fixed_fee_per_order' => 0,
            'extra_fees' => [],
            'program_fees' => ShopFeeConfig::defaultProgramFees(),
            'effective_from' => now()->toDateString(),
            'notes' => 'Skema potongan Shopee awal (0 semua sampai diisi penjual).',
        ]);
    }

    public function refreshToken(): JsonResponse
    {
        $shop = $this->shopResolver->resolve();

        try {
            $updated = $this->shopeeClient->refreshAccessToken($shop);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage(), $e);
        }

        return response()->json([
            'message' => 'Token Shopee berhasil diperbarui.',
            'token_expires_at' => $updated->token_expires_at,
        ]);
    }
}
