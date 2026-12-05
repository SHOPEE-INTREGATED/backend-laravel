<?php

namespace App\Services\Shopee;

use App\Models\ShopeeShop;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ActiveShopResolver
{
    public function resolve(): ShopeeShop
    {
        $connected = ShopeeShop::query()
            ->where('status', 'connected')
            ->latest('id')
            ->first();

        if ($connected) {
            return $connected;
        }

        $any = ShopeeShop::query()->latest('id')->first();
        if (! $any) {
            throw new HttpException(422, 'Belum ada data toko Shopee. Hubungkan toko atau jalankan seeder terlebih dahulu.');
        }

        return $any;
    }
}
