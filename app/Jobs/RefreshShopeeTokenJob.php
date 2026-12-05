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

    public function handle(ShopeeClient $client): void
    {
        $shops = ShopeeShop::query()
            ->where('status', 'connected')
            ->whereNotNull('refresh_token')
            ->get();

        foreach ($shops as $shop) {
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
            }
        }
    }
}
