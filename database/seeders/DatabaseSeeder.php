<?php

namespace Database\Seeders;

use App\Models\ShopeeShop;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $adminEmail = trim((string) env('ADMIN_EMAIL', ''));
        $adminPassword = (string) env('ADMIN_PASSWORD', '');

        if ($adminEmail !== '' && $adminPassword !== '' && User::query()->doesntExist()) {
            User::query()->create([
                'name' => trim((string) env('ADMIN_NAME', 'Pemilik Toko')) ?: 'Pemilik Toko',
                'email' => $adminEmail,
                'password' => Hash::make($adminPassword),
                'email_verified_at' => now(),
            ]);
        }

        if (ShopeeShop::query()->doesntExist()) {
            ShopeeShop::query()->create([
                'shop_id' => 0,
                'shop_name' => 'Shopee Seller',
                'region' => 'ID',
                'status' => 'disconnected',
                'is_sandbox' => (bool) config('shopee.is_sandbox'),
            ]);
        }
    }
}
