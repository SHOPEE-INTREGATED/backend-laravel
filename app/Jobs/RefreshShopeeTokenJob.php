<?php

namespace App\Jobs;

use App\Models\ShopeeShop;
use App\Models\SyncLog;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RefreshShopeeTokenJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public ?int $shopId = null) {}

    public function handle(ShopeeClient $client): void
    {
        if (! isset($this->shopId)) {
            ShopeeShop::query()->where('status', 'connected')->whereNotNull('refresh_token')
                ->eachById(fn (ShopeeShop $shop) => self::dispatch($shop->id));

            return;
        }

        $shop = ShopeeShop::query()->where('status', 'connected')->find($this->shopId);
        if (! $shop || ! $shop->refresh_token) {
            return;
        }

        try {
            $client->refreshAccessToken($shop);
            SyncLog::query()->create([
                'shopee_shop_id' => $shop->id,
                'sync_type' => 'token_refresh',
                'status' => 'success',
                'records_synced' => 1,
                'started_at' => now(),
                'finished_at' => now(),
            ]);
        } catch (Throwable $e) {
            SyncLog::query()->create([
                'shopee_shop_id' => $shop->id,
                'sync_type' => 'token_refresh',
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'started_at' => now(),
                'finished_at' => now(),
            ]);

            throw $e;
        }
    }
}
