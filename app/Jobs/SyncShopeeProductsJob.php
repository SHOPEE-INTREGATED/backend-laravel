<?php

namespace App\Jobs;

use App\Models\ShopeeShop;
use App\Services\Shopee\ShopeeSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncShopeeProductsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly int $shopeeShopId,
    ) {}

    public function handle(ShopeeSyncService $syncService): void
    {
        $shop = ShopeeShop::query()->find($this->shopeeShopId);
        if (! $shop || $shop->status !== 'connected') {
            return;
        }

        $syncService->syncProducts($shop);
    }
}
