<?php

use App\Jobs\RefreshShopeeTokenJob;
use App\Jobs\SyncShopeeOrdersJob;
use App\Jobs\SyncShopeeProductsJob;
use App\Models\ShopeeShop;
use Illuminate\Support\Facades\Schedule;

Schedule::job(new RefreshShopeeTokenJob())->everyThreeHours();

Schedule::call(function (): void {
    ShopeeShop::query()
        ->where('status', 'connected')
        ->each(function (ShopeeShop $shop): void {
            SyncShopeeProductsJob::dispatch($shop->id);
            SyncShopeeOrdersJob::dispatch($shop->id, 3);
        });
})->hourly();
