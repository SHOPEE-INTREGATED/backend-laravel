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
            throw new HttpException(422, 'Toko Shopee belum terhubung. Silakan hubungkan toko Shopee melalui menu Settings.');
        }

        return $shop;
    }

    /**
     * Resolve public/shared branding metadata synchronized between Login and Sidebar.
     * Displays "Shopee Seller" without a custom logo until a Shopee account is connected.
     *
     * @return array{is_shopee_connected: bool, brand_logo: ?string, shopee_logo_url: ?string, is_custom_logo: bool, shop_name: string}
     */
    public function brandPayload(?ShopeeShop $shop = null): array
    {
        $resolved = $shop ?? $this->resolveOptional();
        $isConnected = $resolved !== null && $resolved->status === 'connected';
        $shopName = $isConnected ? trim((string) $resolved->shop_name) : '';

        if (! $isConnected) {
            return [
                'is_shopee_connected' => false,
                'brand_logo' => null,
                'shopee_logo_url' => null,
                'is_custom_logo' => false,
                'shop_name' => 'Shopee Seller',
            ];
        }

        $customLogo = is_string($resolved->brand_logo) && trim($resolved->brand_logo) !== ''
            ? trim($resolved->brand_logo)
            : null;
        $shopeeLogo = is_string($resolved->shopee_logo_url) && trim($resolved->shopee_logo_url) !== ''
            ? trim($resolved->shopee_logo_url)
            : null;

        return [
            'is_shopee_connected' => true,
            'brand_logo' => $customLogo ?? $shopeeLogo,
            'shopee_logo_url' => $shopeeLogo,
            'is_custom_logo' => $customLogo !== null,
            'shop_name' => $shopName !== '' ? $shopName : 'Shopee Seller',
        ];
    }
}
