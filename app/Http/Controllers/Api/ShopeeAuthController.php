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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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

    public function authUrl(Request $request): JsonResponse
    {
        try {
            $state = Str::random(64);
            $redirectUri = url()->query((string) config('shopee.redirect_uri'), ['state' => $state]);
            $authUrl = $this->shopeeClient->buildAuthUrl($redirectUri);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage(), $e);
        }

        $request->session()->put('shopee_oauth', [
            'state' => $state,
            'owner' => $request->user()->getAuthIdentifier(),
            'expires' => now()->addMinutes(10)->timestamp,
        ]);

        return response()->json(['auth_url' => $authUrl])->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request): RedirectResponse
    {
        $code = (string) $request->query('code', '');
        $shopId = (int) $request->query('shop_id', 0);
        $frontendUrl = rtrim((string) config('shopee.frontend_url'), '/');

        if ($code === '' || $shopId <= 0) {
            return redirect()->away($frontendUrl.'/settings?shopee=error&reason=missing_params');
        }

        $pending = $request->session()->get('shopee_oauth');
        $state = $request->query('state');
        if (! is_array($pending) || ! is_string($state)
            || $request->user('web')?->getAuthIdentifier() !== $pending['owner']
            || $pending['expires'] <= now()->timestamp || ! hash_equals($pending['state'], $state)
            || ! Cache::add('shopee_oauth_used:'.$state, true, now()->addMinutes(10))) {
            return redirect()->away($frontendUrl.'/settings?shopee=error&reason=invalid_state');
        }
        $request->session()->forget('shopee_oauth');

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

        $shop = $this->syncService->syncShopProfile($shop);

        $this->ensureDefaultFeeConfig($shop);

        $syncedCount = 0;
        $syncedOrders = 0;
        $syncWarning = false;
        try {
            $syncedCount = $this->syncService->syncProducts($shop, false);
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
            $updated = $this->syncService->syncShopProfile($updated);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage(), $e);
        }

        return response()->json([
            'message' => 'Token Shopee berhasil diperbarui.',
            'token_expires_at' => $updated->token_expires_at,
            'shop_name' => $updated->shop_name,
        ]);
    }

    public function logo(): JsonResponse
    {
        return response()->json($this->shopResolver->brandPayload());
    }

    public function updateLogo(Request $request): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        if ($shop->status !== 'connected') {
            throw new HttpException(422, 'Hubungkan akun Shopee di Pengaturan terlebih dahulu sebelum mengubah foto logo.');
        }

        $validated = $request->validate([
            'logo_data_url' => ['required', 'string', 'max:700000'],
        ]);

        $dataUrl = trim((string) $validated['logo_data_url']);
        if (! preg_match('/^data:image\/(png|jpeg|webp);base64,([A-Za-z0-9+\/=]+)$/', $dataUrl, $matches)) {
            throw ValidationException::withMessages([
                'logo_data_url' => ['Format foto logo harus berupa gambar PNG, JPG, atau WebP yang valid.'],
            ]);
        }

        $binary = base64_decode($matches[2], true);
        if ($binary === false || $binary === '' || strlen($binary) > 512 * 1024) {
            throw ValidationException::withMessages([
                'logo_data_url' => ['Ukuran foto logo maksimal 512 KB setelah dioptimalkan.'],
            ]);
        }

        $imageInfo = @getimagesizefromstring($binary);
        if (
            $imageInfo === false ||
            ($imageInfo['mime'] ?? null) !== 'image/'.$matches[1] ||
            ($imageInfo[0] ?? 0) <= 0 ||
            ($imageInfo[1] ?? 0) <= 0 ||
            $imageInfo[0] > 1024 ||
            $imageInfo[1] > 1024
        ) {
            throw ValidationException::withMessages([
                'logo_data_url' => ['File foto logo tidak valid atau melebihi resolusi maksimum 1024x1024 px.'],
            ]);
        }

        $shop->update(['brand_logo' => $dataUrl]);

        return response()->json([
            'message' => 'Foto logo toko berhasil disimpan.',
            ...$this->shopResolver->brandPayload($shop),
        ]);
    }

    public function destroyLogo(): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        if ($shop->status !== 'connected') {
            throw new HttpException(422, 'Hubungkan akun Shopee di Pengaturan terlebih dahulu sebelum mengubah foto logo.');
        }

        $shop->update(['brand_logo' => null]);
        $payload = $this->shopResolver->brandPayload($shop->fresh() ?? $shop);

        return response()->json([
            'message' => $payload['shopee_logo_url'] !== null
                ? 'Foto logo dikembalikan ke logo akun Shopee.'
                : 'Foto logo dikembalikan ke inisial default.',
            ...$payload,
        ]);
    }
}
