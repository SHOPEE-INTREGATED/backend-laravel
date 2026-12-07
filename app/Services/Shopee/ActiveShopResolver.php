<?php

namespace App\Services\Shopee;

use App\Models\ShopeeShop;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ActiveShopResolver
{
    public function resolveOptional(): ?ShopeeShop
    {
        $connected = ShopeeShop::query()
            ->where('status', 'connected')
            ->latest('id')
            ->first();

        if ($connected) {
            return $connected;
        }

        return ShopeeShop::query()->latest('id')->first();
    }

    public function resolve(): ShopeeShop
    {
        $shop = $this->resolveOptional();
        if (! $shop) {
            throw new HttpException(422, 'Belum ada data toko Shopee. Hubungkan toko atau jalankan seeder terlebih dahulu.');
        }

        return $shop;
    }
}
