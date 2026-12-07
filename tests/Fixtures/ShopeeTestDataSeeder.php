<?php

namespace Tests\Fixtures;

use App\Models\FeeDriftAlert;
use App\Models\HppHistory;
use App\Models\OperationalExpense;
use App\Models\Order;
use App\Models\OrderFinancial;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopeeShop;
use App\Models\ShopFeeConfig;
use App\Models\SyncLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/** Test-only fixture seeder keeping production database/seeders free of dummy catalog and order rows. */
class ShopeeTestDataSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->orderBy('id')->first() ?? User::query()->create([
            'name' => 'Test Owner',
            'email' => 'admin@gesifresh.local',
            'password' => Hash::make('password123'),
            'email_verified_at' => now(),
        ]);

        $shop = ShopeeShop::query()->updateOrCreate(
            ['shop_id' => 999000111],
            [
                'shop_name' => 'Gesi Fresh',
                'region' => 'ID',
                'status' => 'demo',
                'is_sandbox' => true,
                'token_expires_at' => now()->addHours(4),
                'refresh_token_expires_at' => now()->addDays(29),
                'auth_expires_at' => now()->addDays(360),
                'last_synced_at' => now()->subMinutes(5),
                'raw_shop_info' => [
                    'shop_id' => 999000111,
                    'shop_name' => 'Gesi Fresh',
                    'badge' => 'Star+',
                    'product_count' => 128,
                    'follower_count' => 432,
                    'rating_star' => 4.9,
                    'rating_count' => '2,3RB',
                    'chat_performance' => '90%',
                ],
            ]
        );

        $feeConfig = ShopFeeConfig::query()->updateOrCreate(
            [
                'shopee_shop_id' => $shop->id,
                'name' => 'Skema Potongan Shopee',
            ],
            [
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
                'notes' => 'Skema potongan Shopee awal test fixture.',
            ]
        );

        $catalog = self::catalogItems();
        $weightedPool = [];

        foreach ($catalog as $idx => $item) {
            $price = $item['price'];
            $hpp = (float) (round(($price * (0.60 + ($idx % 4) * 0.02)) / 100) * 100);
            $packCost = $price >= 40000 ? 2500.0 : ($price >= 18000 ? 1500.0 : 1000.0);

            $product = Product::query()->updateOrCreate(
                [
                    'shopee_shop_id' => $shop->id,
                    'shopee_item_id' => $item['item_id'],
                ],
                [
                    'item_name' => $item['name'],
                    'item_sku' => $item['sku'],
                    'category_id' => 100630,
                    'status' => 'NORMAL',
                    'has_model' => false,
                    'total_sold_shopee' => $item['sold'],
                    'views' => max(80, $item['sold'] * 14 + 90),
                    'likes' => max(4, (int) round($item['sold'] * 0.45)),
                    'rating_star' => $item['rating'],
                    'last_synced_at' => now()->subMinutes(5),
                ]
            );

            $variant = ProductVariant::query()->updateOrCreate(
                [
                    'product_id' => $product->id,
                    'shopee_model_id' => 0,
                ],
                [
                    'sku' => $item['sku'],
                    'variant_name' => 'Standar',
                    'original_price' => $item['orig_price'],
                    'current_price' => $price,
                    'stock' => $item['stock'],
                    'hpp_amount' => $hpp,
                    'packaging_cost' => $packCost,
                    'target_margin_percent' => 0,
                    'fee_config_id' => null,
                    'shopee_fee_schema' => null,
                ]
            );

            if (! HppHistory::query()->where('product_variant_id', $variant->id)->exists()) {
                HppHistory::query()->create([
                    'product_variant_id' => $variant->id,
                    'old_hpp' => $hpp,
                    'new_hpp' => $hpp,
                    'old_packaging_cost' => $packCost,
                    'new_packaging_cost' => $packCost,
                    'note' => 'Test fixture HPP awal',
                    'changed_by' => $admin->id,
                    'created_at' => now()->subDays(30),
                ]);
            }

            for ($w = 0; $w < $item['monthly_weight']; $w++) {
                $weightedPool[] = $variant;
            }
        }

        if (! Order::query()->where('shopee_shop_id', $shop->id)->exists()) {
            $carriers = ['Shopee Express Instant', 'GrabExpress Instant', 'GoSend Same Day'];
            $hours = [7, 8, 9, 10, 11, 13, 15, 16, 19, 20];
            $poolCount = count($weightedPool);

            for ($dayOffset = 29; $dayOffset >= 0; $dayOffset--) {
                $ordersToday = $dayOffset === 0 ? 4 : (($dayOffset % 3) + 2);

                for ($i = 0; $i < $ordersToday; $i++) {
                    $createdAt = Carbon::now('Asia/Jakarta')
                        ->subDays($dayOffset)
                        ->setHour($hours[($dayOffset * 3 + $i) % count($hours)])
                        ->setMinute(($i * 13 + $dayOffset) % 59);

                    $orderSn = sprintf('26%sGF%02d%02d', $createdAt->format('md'), $dayOffset, $i + 1);

                    $status = match (true) {
                        $dayOffset === 0 && $i >= 2 => 'READY_TO_SHIP',
                        $dayOffset === 0 && $i === 1 => 'PROCESSED',
                        $dayOffset === 1 && $i === 0 => 'SHIPPED',
                        $dayOffset % 11 === 0 && $i === 0 => 'CANCELLED',
                        default => 'COMPLETED',
                    };

                    $fulfillment = match ($status) {
                        'READY_TO_SHIP' => 'UNPROCESSED',
                        'PROCESSED' => 'LABEL_PRINTED',
                        'SHIPPED', 'COMPLETED' => 'HANDED_OVER',
                        default => 'CANCELLED',
                    };

                    $lineCount = ($i % 2) + 1;
                    $chosenVariants = [];
                    for ($l = 0; $l < $lineCount; $l++) {
                        $idx = ($dayOffset * 17 + $i * 7 + $l * 23) % $poolCount;
                        $chosenVariants[] = $weightedPool[$idx];
                    }

                    $uniqueVariants = [];
                    foreach ($chosenVariants as $v) {
                        $uniqueVariants[$v->id] = $v;
                    }

                    $grossSales = 0.0;
                    $totalHpp = 0.0;
                    $sellerDiscountTotal = 0.0;

                    $orderLines = [];
                    foreach (array_values($uniqueVariants) as $lineIdx => $variant) {
                        $qty = (($dayOffset + $i + $lineIdx) % 2) + 1;
                        $sellingPrice = (float) $variant->current_price;
                        $origPrice = (float) $variant->original_price;
                        $grossSales += $sellingPrice * $qty;
                        $totalHpp += ($variant->hpp_amount + $variant->packaging_cost) * $qty;
                        $sellerDiscountTotal += max(0.0, ($origPrice - $sellingPrice) * $qty);

                        $orderLines[] = [
                            'variant' => $variant,
                            'qty' => $qty,
                            'selling_price' => $sellingPrice,
                            'orig_price' => $origPrice,
                        ];
                    }

                    $order = Order::query()->create([
                        'shopee_shop_id' => $shop->id,
                        'shopee_order_sn' => $orderSn,
                        'order_status' => $status,
                        'internal_fulfillment_status' => $fulfillment,
                        'buyer_username' => 'pelanggan_test_'.(($dayOffset + $i) % 24 + 1),
                        'recipient_name' => 'Pembeli '.(($dayOffset + $i) % 24 + 1),
                        'shipping_carrier' => $carriers[($dayOffset + $i) % count($carriers)],
                        'tracking_number' => in_array($status, ['SHIPPED', 'COMPLETED'], true) ? 'SPXID'.$createdAt->format('ymd').$i : null,
                        'total_amount' => round($grossSales, 2),
                        'order_created_at' => $createdAt,
                        'order_paid_at' => $status === 'CANCELLED' ? null : $createdAt->copy()->addMinutes(4),
                        'completed_at' => $status === 'COMPLETED' ? $createdAt->copy()->addHours(18) : null,
                        'escrow_synced_at' => $status === 'COMPLETED' ? $createdAt->copy()->addHours(18) : null,
                    ]);

                    foreach ($orderLines as $line) {
                        /** @var ProductVariant $v */
                        $v = $line['variant'];
                        OrderItem::query()->create([
                            'order_id' => $order->id,
                            'product_variant_id' => $v->id,
                            'shopee_item_id' => $v->product->shopee_item_id,
                            'shopee_model_id' => $v->shopee_model_id,
                            'sku_snapshot' => $v->sku,
                            'item_name_snapshot' => $v->product->item_name,
                            'variant_name_snapshot' => $v->variant_name,
                            'quantity' => $line['qty'],
                            'original_price' => $line['orig_price'],
                            'selling_price' => $line['selling_price'],
                            'hpp_snapshot' => $v->hpp_amount,
                            'packaging_cost_snapshot' => $v->packaging_cost,
                        ]);
                    }

                    if ($status === 'CANCELLED') {
                        continue;
                    }

                    $commissionRate = $dayOffset <= 6 ? 0.075 : 0.060;
                    $serviceRate = 0.045;
                    $txRate = 0.015;
                    $fixedFee = 1250.00;
                    $voucher = ($i === 0 && $dayOffset % 5 === 0) ? 2000.00 : 0.00;

                    $commissionFee = round($grossSales * $commissionRate, 2);
                    $serviceFee = round($grossSales * $serviceRate, 2);
                    $txFee = round($grossSales * $txRate, 2);
                    $campaignFee = $dayOffset <= 6 ? $fixedFee : 0.00;

                    $escrow = round($grossSales - $commissionFee - $serviceFee - $txFee - $campaignFee - $voucher, 2);
                    $grossProfit = round($escrow - $totalHpp, 2);

                    OrderFinancial::query()->create([
                        'order_id' => $order->id,
                        'seller_gross_sales' => round($grossSales, 2),
                        'escrow_amount' => $escrow,
                        'commission_fee' => $commissionFee,
                        'service_fee' => $serviceFee,
                        'seller_transaction_fee' => $txFee,
                        'campaign_fee' => $campaignFee,
                        'voucher_from_seller' => $voucher,
                        'seller_coin_cash_back' => 0,
                        'seller_discount' => round($sellerDiscountTotal, 2),
                        'implicit_total_deduction' => round($grossSales - $escrow, 2),
                        'total_hpp' => round($totalHpp, 2),
                        'gross_profit' => $grossProfit,
                        'is_estimated' => $status !== 'COMPLETED',
                        'raw_escrow_payload' => $status === 'COMPLETED' ? [
                            'order_sn' => $orderSn,
                            'order_income' => [
                                'escrow_amount' => $escrow,
                                'commission_fee' => $commissionFee,
                                'service_fee' => $serviceFee,
                                'seller_transaction_fee' => $txFee,
                                'campaign_fee' => $campaignFee,
                                'voucher_from_seller' => $voucher,
                            ],
                        ] : null,
                    ]);
                }
            }
        }

        if (! OperationalExpense::query()->where('shopee_shop_id', $shop->id)->exists()) {
            $expenseSeeds = [
                ['days_ago' => 24, 'category' => 'packaging_bulk', 'amount' => 280000, 'desc' => 'Kardus & Mika Packing'],
                ['days_ago' => 16, 'category' => 'ads', 'amount' => 220000, 'desc' => 'Saldo Iklan Toko'],
                ['days_ago' => 9, 'category' => 'rent', 'amount' => 350000, 'desc' => 'Listrik & Penyimpanan'],
                ['days_ago' => 2, 'category' => 'salary', 'amount' => 650000, 'desc' => 'Insentif Tim Packing'],
                ['days_ago' => 1, 'category' => 'ads', 'amount' => 145000, 'desc' => 'Iklan Produk Unggulan'],
            ];

            foreach ($expenseSeeds as $exp) {
                OperationalExpense::query()->create([
                    'shopee_shop_id' => $shop->id,
                    'expense_date' => now()->subDays($exp['days_ago'])->toDateString(),
                    'category' => $exp['category'],
                    'amount' => $exp['amount'],
                    'description' => $exp['desc'],
                    'created_by' => $admin->id,
                ]);
            }
        }

        if (! FeeDriftAlert::query()->where('shopee_shop_id', $shop->id)->where('status', 'pending')->exists()) {
            FeeDriftAlert::query()->create([
                'shopee_shop_id' => $shop->id,
                'shop_fee_config_id' => $feeConfig->id,
                'configured_rate' => 14.5000,
                'observed_rate' => 15.8500,
                'configured_fixed_fee' => 1250.00,
                'observed_fixed_fee' => 1250.00,
                'sample_order_count' => 18,
                'status' => 'pending',
                'detected_at' => now()->subMinutes(5),
                'details' => [
                    'note' => 'Terdeteksi kenaikan rasio potongan aktual pada 18 pesanan COMPLETED terakhir.',
                ],
            ]);
        }

        SyncLog::query()->firstOrCreate(
            ['shopee_shop_id' => $shop->id, 'sync_type' => 'catalog_seed'],
            [
                'status' => 'success',
                'records_synced' => count($catalog),
                'started_at' => now()->subMinutes(6),
                'finished_at' => now()->subMinutes(5),
                'meta' => ['message' => 'Fixture test katalog produk dimuat.'],
            ]
        );
    }

    /**
     * @return list<array{
     *   item_id: int,
     *   sku: string,
     *   name: string,
     *   price: int,
     *   orig_price: int,
     *   sold: int,
     *   rating: float|null,
     *   stock: int,
     *   monthly_weight: int
     * }>
     */
    private static function catalogItems(): array
    {
        $raw = [
            ['Jeruk Wogan/ Wokam (Jeruk Impor Mandarin premium)', 30250, 175, 4.9, 52, true, 21, 302500],
            ['Ubi Cilembu Matang (oven) 1 kg', 24506, 134, 5.0, 35, false, 21],
            ['Mangga Harumanis Fresh', 17750, 181, 4.9, 50, false, 19],
            ['Aneka Cabe Rawit Cabe Keriting Cabe Hijau Cabe Lalap', 8950, 86, 4.8, 55, false, 18],
            ['Mangga Kiojay MATENG (khusus instan)', 16400, 101, 4.9, 30, false, 17],
            ['Mangga Kiojay Fresh Premium 500-800 gram | Mangga Rujak Thailand', 21000, 690, 4.8, 60, true, 17],
            ['Alpukat mentega | alpukat Lokal Fresh 1 kg isi 3-4 buah', 20200, 1000, 4.7, 48, false, 15],
            ['Jeruk Santang madu Fresh 1 kg', 40000, 204, 5.0, 45, false, 10],
            ['Nangka Kupas Fresh 1 Pack', 26540, 186, 4.9, 24, false, 9],
            ['Pisang Ambon Cavendish Fresh', 28645, 141, 5.0, 26, false, 8],
            ['Salak Pondoh 1 Kg 500 Gram Kualitas Super Manis', 15846, 143, 5.0, 48, false, 7],
            ['Mangga Madu Manis Fresh Manalagi 1 Kg 500 Gram', 20500, 140, 4.6, 30, false, 7],
            ['Anggur Hijau Muscat | Anggur Hijau Fresh | Khusus Instan', 53500, 127, 4.9, 22, false, 6],
            ['Buah Naga Merah Fresh 1 kg', 35211, 121, 5.0, 34, false, 6],
            ['Jambu Kristal Fresh 1 kg', 20256, 118, 4.9, 40, false, 6],
            ['Pisang Emas 1 Sisir Fresh', 27450, 113, 5.0, 21, false, 5],
            ['Nanas Manis Fresh | Kupas Tidak Kupas', 21999, 110, 4.9, 28, false, 5],
            ['Jeruk Malang Manis | Jeruk Lokal Manis Fresh', 20540, 106, 5.0, 36, false, 5],
            ['Buah Manggis Fresh', 29458, 100, 5.0, 32, false, 5],
            ['Pisang Rojo 1 Sisir Pisang Raja Fresh', 44225, 69, 5.0, 18, false, 4],
            ['Telur Ayam Kampung Mentah fresh Butiran | Telur Ayam kampung Organik', 5585, 107, 5.0, 120, false, 8],
            ['Tempe Daun Segar Kualitas Premium dari bahan Alami', 12000, 65, 5.0, 42, false, 5],
            ['Tahu Bulat mentah tinggal goreng isi 10 pcs (khusus Instan)', 9985, 64, 5.0, 30, false, 5],
            ['Tahu Susu 1 Pack', 19985, 63, 5.0, 25, false, 4],
            ['Telur Ayam Negeri Premium Fresh Grosir 1 Kg', 15500, 53, 5.0, 45, false, 4],
            ['Telur Omega 3 EGG isi 10 butir (KHUSUS INSTAN)', 44865, 56, 4.4, 22, false, 4],
            ['Tahu Putih Kedelai Asli', 10985, 32, 5.0, 28, false, 3],
            ['Ayam ungkep Bumbu lengkuas isi 4-5 potong | Khusus Instan', 47999, 36, 4.8, 3, false, 3],
            ['Lele Marinasi isi 5 potong | Khusus Instan', 37985, 32, 5.0, 5, false, 3],
            ['Ikan Nila Marinasi isi 4 potong | Khusus Instan', 39999, 32, 5.0, 4, false, 3],
            ['Brokoli Hijau Kualitas Premium Hasil Dari Petani', 18659, 93, 4.8, 30, false, 5],
            ['Paket Mix Bawang Merah Bawang Putih', 12950, 58, 5.0, 40, false, 4],
            ['Paket Bumbu Dapur Komplit Laos Sereh Kunyit Jahe Kencur Daun Jeruk Daun Salam', 7580, 33, 4.9, 44, false, 2],
            ['Jeruk Sunkist Fresh', 29513, 6, 5.0, 20, false, 1],
            ['Tahu coklat 1 bungkus 6-7 pcs', 9850, 0, null, 25, false, 0],
            ['Stroberi Jumbo Fresh Strawberry Premium 2 Baris Mika i', 29250, 889, 4.9, 0, false, 0],
            ['Duku Palembang Manis Fresh', 26250, 77, 5.0, 0, false, 0],
            ['Lychee Manis / Buah Leci manis Fresh', 55750, 46, 5.0, 0, false, 0],
            ['Pear Jambu / Pear Packham / Pir Hijau Fresh', 29999, 27, 4.8, 0, false, 0],
            ['DIMSUM ISI 50 TOPPING MIX FREE SAOS FRESH BARU ki', 119000, 1, 5.0, 0, false, 0],
        ];

        $items = [];
        foreach ($raw as $index => $row) {
            $seq = $index + 1;
            $price = (int) $row[1];

            $items[] = [
                'item_id' => 2000000 + $seq,
                'sku' => sprintf('GF-%03d', $seq),
                'name' => $row[0],
                'price' => $price,
                'orig_price' => $row[7] ?? $price,
                'sold' => (int) $row[2],
                'rating' => $row[3],
                'stock' => (int) $row[4],
                'monthly_weight' => (int) $row[6],
            ];
        }

        return $items;
    }
}
