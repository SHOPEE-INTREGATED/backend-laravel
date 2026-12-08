<?php

namespace Tests\Feature;

use App\Jobs\ProcessShopeeWebhookJob;
use App\Jobs\RefreshShopeeTokenJob;
use App\Models\FeeDriftAlert;
use App\Models\OperationalExpense;
use App\Models\Order;
use App\Models\OrderFinancial;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopeeShop;
use App\Models\ShopFeeConfig;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\Analytics\FeeDriftDetectorService;
use App\Services\Analytics\SalesAnalyticsService;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeSyncService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Fixtures\ShopeeTestDataSeeder;
use Tests\TestCase;

class ShopeeDashboardApiTest extends TestCase
{
    use RefreshDatabase;

    private function startShopeeAuthorization(User $user): string
    {
        $url = $this->actingAs($user)->getJson('/api/shopee/auth-url')->assertOk()->json('auth_url');
        parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
        parse_str(parse_url($parameters['redirect'], PHP_URL_QUERY), $callback);
        $this->assertNotEmpty($callback['state']);

        return $callback['state'];
    }

    public function test_order_dates_and_expenses_match_daily_reporting_in_jakarta(): void
    {
        $shop = ShopeeShop::query()->firstOrFail();
        $day = Carbon::parse('2030-01-08 01:30', 'Asia/Jakarta');
        $order = app(ShopeeSyncService::class)->upsertOrderFromDetail($shop, [
            'order_sn' => 'TEST-JAKARTA',
            'create_time' => $day->timestamp,
            'pay_time' => $day->timestamp,
            'order_status' => 'READY_TO_SHIP',
        ]);
        $this->assertEquals($day->timestamp, $order->order_created_at->timestamp);
        $this->assertEquals($day->timestamp, $order->order_paid_at->timestamp);

        $old = $day->copy()->utc()->toDateTimeString();
        $order->update(['order_created_at' => $old]);
        $repair = require database_path('migrations/2026_12_08_000014_correct_shopee_order_times.php');
        $repair->up();
        $repair->up();
        $this->assertEquals($day->timestamp, $order->fresh()->order_created_at->timestamp);

        $analytics = app(SalesAnalyticsService::class);
        $this->assertSame(1, $analytics->summary($shop, $day, $day)['total_orders']);
        $nextDay = $day->copy()->addDay();
        OperationalExpense::create([
            'shopee_shop_id' => $shop->id, 'expense_date' => $nextDay->toDateString(),
            'category' => 'Utilitas', 'amount' => 25000,
        ]);
        $point = $analytics->salesTrend($shop, 'day', $nextDay, $nextDay)[0];
        $this->assertSame(0, $point['orders_count']);
        $this->assertSame(-25000.0, $point['net_profit']);
        $this->assertSame($analytics->summary($shop, $nextDay, $nextDay)['net_profit'], $point['net_profit']);
    }

    public function test_refresh_failure_is_logged_and_propagated_to_the_queue(): void
    {
        $shop = ShopeeShop::query()->firstOrFail();
        $shop->update(['status' => 'connected', 'refresh_token' => 'test']);
        config(['shopee.partner_id' => 123, 'shopee.partner_key' => 'test']);
        Http::fake(['*' => Http::response(['message' => 'temporary failure'], 503)]);
        try {
            (new RefreshShopeeTokenJob($shop->id))->handle(app(ShopeeClient::class));
            $this->fail('Expected the queue to receive a refresh failure.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('503', $error->getMessage());
            $this->assertDatabaseHas('sync_logs', ['shopee_shop_id' => $shop->id, 'sync_type' => 'token_refresh', 'status' => 'failed']);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ShopeeTestDataSeeder::class);
    }

    public function test_unauthenticated_requests_are_rejected_and_login_works(): void
    {
        $this->getJson('/api/dashboard')->assertStatus(401);

        $this->postJson('/api/login', [
            'email' => 'admin@gesifresh.local',
            'password' => 'password123',
        ])->assertOk()->assertJsonPath('user.email', 'admin@gesifresh.local');

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'shop' => ['shop_id', 'shop_name', 'status'],
                'kpi_today',
                'kpi_week',
                'kpi_month',
                'sales_trend',
                'pending_drift_alert',
                'alerts',
            ]);
    }

    public function test_hpp_and_price_update_record_history_without_promo_locks(): void
    {
        $user = User::query()->firstOrFail();
        $variant = ProductVariant::query()->firstOrFail();

        $this->actingAs($user)
            ->patchJson("/api/variants/{$variant->id}/hpp", [
                'hpp_amount' => 65000,
                'packaging_cost' => 5000,
                'target_margin_percent' => 25,
                'note' => 'Kenaikan harga supplier salmon',
            ])
            ->assertOk()
            ->assertJsonPath('variant.hpp_amount', 65000);

        $this->assertDatabaseHas('hpp_histories', [
            'product_variant_id' => $variant->id,
            'new_hpp' => 65000,
            'note' => 'Kenaikan harga supplier salmon',
        ]);

        $this->actingAs($user)
            ->patchJson("/api/variants/{$variant->id}/price", [
                'original_price' => 112000,
            ])
            ->assertOk()
            ->assertJsonPath('variant.original_price', 112000);
    }

    public function test_fee_drift_detector_and_apply_alert_flow(): void
    {
        $user = User::query()->firstOrFail();

        $res = $this->actingAs($user)
            ->postJson('/api/fee-configs/detect-drift')
            ->assertOk();

        $alertId = $res->json('alert.id');
        $this->assertNotNull($alertId);

        $this->actingAs($user)
            ->postJson("/api/fee-drift-alerts/{$alertId}/apply")
            ->assertOk()
            ->assertJsonPath('alert.status', 'applied');

        $this->assertSame('applied', FeeDriftAlert::query()->findOrFail($alertId)->status);
    }

    public function test_webhook_verifies_raw_body_hmac_signature_and_queues_job(): void
    {
        Queue::fake();

        config([
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.webhook_url' => 'https://demo.ngrok-free.app/api/webhooks/shopee',
        ]);

        $rawPayload = '{"shop_id":999000111,"code":3,"timestamp":1733280000,"data":{"order_sn":"261204TEST001","status":"READY_TO_SHIP"}}';

        // Invalid signature rejected
        $this->call('POST', '/api/webhooks/shopee', [], [], [], [
            'HTTP_AUTHORIZATION' => 'invalid_signature',
            'CONTENT_TYPE' => 'application/json',
        ], $rawPayload)->assertStatus(401);

        // Valid signature accepted and dispatched
        $validSignature = hash_hmac(
            'sha256',
            'https://demo.ngrok-free.app/api/webhooks/shopee|'.$rawPayload,
            'test_partner_key_123',
        );

        $this->call('POST', '/api/webhooks/shopee', [], [], [], [
            'HTTP_AUTHORIZATION' => $validSignature,
            'CONTENT_TYPE' => 'application/json',
        ], $rawPayload)->assertOk();

        $this->assertDatabaseHas('webhook_events', [
            'event_code' => 3,
            'order_sn' => '261204TEST001',
            'status' => 'pending',
        ]);

        Queue::assertPushed(ProcessShopeeWebhookJob::class);
    }

    public function test_all_dashboard_module_endpoints_return_expected_payloads(): void
    {
        $user = User::query()->firstOrFail();

        $this->actingAs($user)
            ->getJson('/api/products?sort=asc&days=30')
            ->assertOk()
            ->assertJsonStructure([
                'products',
                'ranking',
                'items' => ['data', 'current_page', 'last_page', 'per_page', 'total'],
                'status_counts',
            ]);

        $this->actingAs($user)
            ->postJson('/api/pricing-calculator/calculate', [
                'hpp_amount' => 21000,
                'packaging_cost' => 2500,
                'target_margin_percent' => 20,
            ])
            ->assertOk()
            ->assertJsonStructure(['fee_config', 'recommendation' => ['break_even_price', 'recommended_price', 'simulation']])
            ->assertJsonMissingPath('recommendation.strikethrough_price')
            ->assertJsonMissingPath('custom_simulation');

        $this->actingAs($user)
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonStructure(['orders' => ['data'], 'status_counts']);

        $this->actingAs($user)
            ->getJson('/api/analytics/strategy?days=30')
            ->assertOk()
            ->assertJsonStructure(['summary', 'strategy' => ['product_quadrant', 'hourly_heatmap', 'fee_breakdown'], 'ranking_asc', 'ranking_desc']);

        // Promotions routes are completely removed
        $this->actingAs($user)->getJson('/api/promotions')->assertStatus(404);

        $expenseRes = $this->actingAs($user)
            ->postJson('/api/expenses', [
                'expense_date' => now()->toDateString(),
                'category' => 'ads',
                'amount' => 150000,
                'description' => 'Test iklan harian',
            ])
            ->assertCreated();

        $expenseId = $expenseRes->json('expense.id');
        $this->actingAs($user)->deleteJson("/api/expenses/{$expenseId}")->assertOk();

        $this->actingAs($user)
            ->getJson('/api/shopee/status')
            ->assertOk()
            ->assertJsonStructure(['is_configured', 'shop', 'recent_sync_logs', 'recent_webhooks']);
    }

    public function test_custom_date_range_works_and_validates_order_on_products_and_strategy(): void
    {
        $user = User::query()->firstOrFail();
        $from = now('Asia/Jakarta')->subDays(6)->toDateString();
        $to = now('Asia/Jakarta')->toDateString();

        $this->actingAs($user)
            ->getJson("/api/products?from={$from}&to={$to}&sort=asc")
            ->assertOk()
            ->assertJsonPath('period.is_custom', true)
            ->assertJsonPath('period.from', $from)
            ->assertJsonPath('period.to', $to)
            ->assertJsonPath('period_days', 7);

        $this->actingAs($user)
            ->getJson("/api/analytics/strategy?from={$from}&to={$to}")
            ->assertOk()
            ->assertJsonPath('period.is_custom', true)
            ->assertJsonPath('period.from', $from)
            ->assertJsonPath('period.to', $to)
            ->assertJsonPath('period_days', 7);

        // Invalid range: to before from
        $this->actingAs($user)
            ->getJson("/api/products?from={$to}&to={$from}")
            ->assertStatus(422);

        $this->actingAs($user)
            ->getJson("/api/analytics/strategy?from={$to}&to={$from}")
            ->assertStatus(422);
    }

    public function test_shopee_fee_schema_starts_at_zero_and_calculates_with_program_fees(): void
    {
        $user = User::query()->firstOrFail();
        $feeConfig = ShopFeeConfig::query()->firstOrFail();

        $this->assertSame(0.0, (float) $feeConfig->commission_rate);
        $this->assertSame(0.0, (float) $feeConfig->fixed_fee_per_order);
        $this->assertSame(0.0, $feeConfig->totalPercentRate());
        $this->assertCount(5, $feeConfig->program_fees);

        $this->actingAs($user)
            ->putJson("/api/fee-configs/{$feeConfig->id}", [
                'commission_rate' => 6.0,
                'fixed_fee_per_order' => 1250,
                'program_fees' => [
                    ['key' => 'gratis_ongkir_xtra', 'enabled' => true, 'rate' => 4.5],
                    ['key' => 'promo_xtra', 'enabled' => true, 'rate' => 2.0],
                    ['key' => 'live_video_xtra', 'enabled' => false, 'rate' => 3.0],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('fee_config.commission_rate', 6)
            ->assertJsonPath('fee_config.service_fee_rate', 6.5)
            ->assertJsonPath('fee_config.ads_buffer_rate', 0)
            ->assertJsonPath('fee_config.fixed_fee_per_order', 1250);

        $calcRes = $this->actingAs($user)
            ->postJson('/api/pricing-calculator/calculate', [
                'hpp_amount' => 20000,
                'packaging_cost' => 2500,
                'fee_config_id' => $feeConfig->id,
                'target_margin_percent' => 20,
            ])
            ->assertOk();

        $this->assertSame(12.5, (float) $calcRes->json('recommendation.fee_percent_rate'));
        $this->assertSame(1250.0, (float) $calcRes->json('recommendation.fixed_fee_per_order'));
    }

    public function test_per_variant_fee_schema_and_target_margin_stay_isolated_between_products(): void
    {
        $user = User::query()->firstOrFail();
        $variants = ProductVariant::query()->orderBy('id')->limit(2)->get();
        $variantA = $variants[0];
        $variantB = $variants[1];

        // Both products start with target_margin_percent = 0 and no per-product Shopee fee schema
        $this->assertSame(0.0, (float) $variantA->target_margin_percent);
        $this->assertSame(0.0, (float) $variantB->target_margin_percent);
        $this->assertNull($variantA->shopee_fee_schema);
        $this->assertNull($variantB->shopee_fee_schema);

        // Saving Shopee fee schema + pricing on Variant A does not bleed into Variant B
        $this->actingAs($user)
            ->patchJson("/api/variants/{$variantA->id}/fee-schema", [
                'commission_rate' => 8.0,
                'fixed_fee_per_order' => 1500,
                'program_fees' => [
                    ['key' => 'promo_xtra', 'rate' => 2.0],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('variant.shopee_fee_schema.commission_rate', 8)
            ->assertJsonPath('variant.shopee_fee_schema.service_fee_rate', 2)
            ->assertJsonPath('variant.shopee_fee_schema.fixed_fee_per_order', 1500);

        $this->actingAs($user)
            ->patchJson("/api/variants/{$variantA->id}/pricing", [
                'original_price' => 38000,
                'hpp_amount' => 22000,
                'packaging_cost' => 2000,
                'target_margin_percent' => 25,
            ])
            ->assertOk();

        // Variant A calculates with 10% + Rp 1.500 and persists Target Profit across sessions, whereas Variant B stays at 0
        $calcA = $this->actingAs($user)
            ->postJson('/api/pricing-calculator/calculate', [
                'variant_id' => $variantA->id,
                'hpp_amount' => 22000,
                'packaging_cost' => 2000,
                'target_margin_percent' => 15,
            ])
            ->assertOk();
        $this->assertSame(10.0, (float) $calcA->json('recommendation.fee_percent_rate'));
        $this->assertSame(1500.0, (float) $calcA->json('recommendation.fixed_fee_per_order'));
        $this->assertSame(15.0, (float) $variantA->fresh()->target_margin_percent);

        $calcB = $this->actingAs($user)
            ->postJson('/api/pricing-calculator/calculate', [
                'variant_id' => $variantB->id,
                'hpp_amount' => (float) $variantB->hpp_amount,
                'packaging_cost' => (float) $variantB->packaging_cost,
                'target_margin_percent' => (float) $variantB->target_margin_percent,
            ])
            ->assertOk();
        $this->assertSame(0.0, (float) $calcB->json('recommendation.fee_percent_rate'));
        $this->assertSame(0.0, (float) $calcB->json('recommendation.fixed_fee_per_order'));

        $freshB = $variantB->fresh();
        $this->assertSame(0.0, (float) $freshB->target_margin_percent);
        $this->assertNull($freshB->shopee_fee_schema);
    }

    public function test_apply_calculated_pricing_updates_price_and_hpp_atomically(): void
    {
        $user = User::query()->firstOrFail();
        $variant = ProductVariant::query()->firstOrFail();

        $this->actingAs($user)
            ->patchJson("/api/variants/{$variant->id}/pricing", [
                'original_price' => 42500,
                'hpp_amount' => 26000,
                'packaging_cost' => 3000,
                'target_margin_percent' => 22.5,
                'note' => 'Sesuaikan dari kalkulator HPP',
            ])
            ->assertOk()
            ->assertJsonPath('pushed_to_shopee', false)
            ->assertJsonPath('variant.original_price', 42500)
            ->assertJsonPath('variant.current_price', 42500)
            ->assertJsonPath('variant.hpp_amount', 26000)
            ->assertJsonPath('variant.packaging_cost', 3000)
            ->assertJsonPath('variant.target_margin_percent', 22.5);

        $this->assertDatabaseHas('hpp_histories', [
            'product_variant_id' => $variant->id,
            'new_hpp' => 26000,
            'new_packaging_cost' => 3000,
            'note' => 'Sesuaikan dari kalkulator HPP',
        ]);
    }

    public function test_sync_products_pulls_normal_and_unlisted_items_and_oauth_callback_auto_syncs(): void
    {
        $user = User::query()->firstOrFail();

        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
            'shopee.frontend_url' => 'http://localhost:5173',
        ]);

        Http::fake([
            '*/api/v2/auth/token/get*' => Http::response([
                'access_token' => 'live_access_tok',
                'refresh_token' => 'live_refresh_tok',
                'expire_in' => 14400,
            ]),
            '*/api/v2/shop/get_shop_info*' => Http::response([
                'response' => [
                    'shop_name' => 'Gesi Fresh Live',
                    'region' => 'ID',
                ],
            ]),
            '*/api/v2/product/get_item_list*' => function (HttpClientRequest $req) {
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $query);
                $status = $query['item_status'] ?? '';
                if ($status === 'NORMAL') {
                    return Http::response([
                        'response' => [
                            'item' => [['item_id' => 7001]],
                            'has_next_page' => false,
                        ],
                    ]);
                }

                if ($status === 'UNLIST') {
                    return Http::response([
                        'response' => [
                            'item' => [['item_id' => 7002]],
                            'has_next_page' => false,
                        ],
                    ]);
                }

                return Http::response([
                    'response' => [
                        'item' => [],
                        'has_next_page' => false,
                    ],
                ]);
            },
            '*/api/v2/product/get_item_base_info*' => function (HttpClientRequest $req) {
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $query);
                $ids = (string) ($query['item_id_list'] ?? '');
                if ($ids === '7001') {
                    return Http::response([
                        'response' => [
                            'item_list' => [[
                                'item_id' => 7001,
                                'item_name' => 'Mangga Shopee Aktif',
                                'item_sku' => 'LIVE-001',
                                'item_status' => 'NORMAL',
                                'has_model' => false,
                                'price_info' => [['original_price' => 25000, 'current_price' => 25000]],
                                'stock_info_v2' => ['summary_info' => ['total_available_stock' => 40]],
                            ]],
                        ],
                    ]);
                }

                return Http::response([
                    'response' => [
                        'item_list' => [[
                            'item_id' => 7002,
                            'item_name' => 'Leci Shopee Diarsipkan',
                            'item_sku' => 'LIVE-002',
                            'item_status' => 'UNLIST',
                            'has_model' => false,
                            'price_info' => [['original_price' => 58000, 'current_price' => 58000]],
                            'stock_info_v2' => ['summary_info' => ['total_available_stock' => 0]],
                        ]],
                    ],
                ]);
            },
            '*/api/v2/product/get_item_extra_info*' => Http::response(['response' => ['item_list' => []]]),
            '*/api/v2/product/update_price*' => Http::response(['response' => ['failure_list' => []]]),
        ]);

        // OAuth callback automatically creates shop, default fee config, and syncs NORMAL + UNLIST products
        $state = $this->startShopeeAuthorization($user);
        $callback = '/api/shopee/callback?code=authcode123&shop_id=555666&state='.$state;
        $this->get('/api/shopee/callback?code=invalid&shop_id=555666')->assertRedirectContains('reason=invalid_state');
        $callbackRes = $this->get($callback);
        $this->get($callback)->assertRedirectContains('reason=invalid_state');
        $callbackRes->assertRedirect('http://localhost:5173/settings?shopee=connected&synced_products=2');

        $connectedShop = ShopeeShop::query()->where('shop_id', 555666)->firstOrFail();
        $this->assertSame('connected', $connectedShop->status);
        $this->assertSame('Gesi Fresh Live', $connectedShop->shop_name);

        // Connected shop overrides demo shop catalog and provides both NORMAL and UNLIST items
        $this->actingAs($user)
            ->getJson('/api/products?status=ALL')
            ->assertOk()
            ->assertJsonCount(2, 'products')
            ->assertJsonPath('status_counts.ALL', 2)
            ->assertJsonPath('status_counts.NORMAL', 1)
            ->assertJsonPath('status_counts.UNLIST', 1);

        $this->actingAs($user)
            ->getJson('/api/products?status=UNLIST')
            ->assertOk()
            ->assertJsonCount(1, 'products')
            ->assertJsonPath('products.0.item_name', 'Leci Shopee Diarsipkan');

        // Applying pricing calculator output pushes price update directly to connected Shopee API
        $liveProduct = Product::query()->where('shopee_shop_id', $connectedShop->id)->where('shopee_item_id', 7001)->firstOrFail();
        $liveVariant = $liveProduct->variants()->firstOrFail();
        $this->assertSame(0.0, (float) $liveVariant->hpp_amount);
        $this->assertSame(0.0, (float) $liveVariant->packaging_cost);
        $this->assertSame(0.0, (float) $liveVariant->target_margin_percent);

        $this->actingAs($user)
            ->patchJson("/api/variants/{$liveVariant->id}/pricing", [
                'original_price' => 31500,
                'hpp_amount' => 19000,
                'packaging_cost' => 1500,
                'target_margin_percent' => 20,
            ])
            ->assertOk()
            ->assertJsonPath('pushed_to_shopee', true)
            ->assertJsonPath('variant.original_price', 31500);
    }

    public function test_products_and_pricing_calculator_tables_paginate_10_per_page_with_separated_hpp_data(): void
    {
        $user = User::query()->firstOrFail();
        $shop = ShopeeShop::query()->firstOrFail();

        for ($i = 1; $i <= 12; $i++) {
            $product = Product::query()->create([
                'shopee_shop_id' => $shop->id,
                'shopee_item_id' => 90000 + $i,
                'item_name' => sprintf('Produk Uji Paginasi %02d', $i),
                'item_sku' => sprintf('GF-PAGE-%02d', $i),
                'status' => $i === 12 ? 'UNLIST' : 'NORMAL',
                'has_model' => false,
                'total_sold_shopee' => $i,
            ]);

            ProductVariant::query()->create([
                'product_id' => $product->id,
                'shopee_model_id' => 0,
                'sku' => sprintf('GF-PAGE-%02d', $i),
                'variant_name' => 'Standar',
                'original_price' => 30000 + ($i * 1000),
                'current_price' => 29000 + ($i * 1000),
                'stock' => 4 + $i,
                'hpp_amount' => 15000 + ($i * 500),
                'packaging_cost' => 1200,
                'target_margin_percent' => 18,
            ]);
        }

        $totalVariants = ProductVariant::query()
            ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $shop->id))
            ->count();

        $productsPage1 = $this->actingAs($user)
            ->getJson('/api/products?page=1&per_page=10')
            ->assertOk()
            ->assertJsonPath('items.current_page', 1)
            ->assertJsonPath('items.per_page', 10)
            ->assertJsonPath('items.total', $totalVariants)
            ->assertJsonCount(10, 'items.data');

        $this->assertArrayHasKey('revenue_period', $productsPage1->json('items.data.0'));
        $this->assertArrayHasKey('original_price', $productsPage1->json('items.data.0'));

        $this->actingAs($user)
            ->getJson('/api/products?page=2&per_page=10')
            ->assertOk()
            ->assertJsonPath('items.current_page', 2)
            ->assertJsonCount(min(10, $totalVariants - 10), 'items.data');

        $calcPage1 = $this->actingAs($user)
            ->getJson('/api/pricing-calculator?page=1&per_page=10')
            ->assertOk()
            ->assertJsonCount($totalVariants, 'variants')
            ->assertJsonPath('hpp_table.current_page', 1)
            ->assertJsonPath('hpp_table.per_page', 10)
            ->assertJsonPath('hpp_table.total', $totalVariants)
            ->assertJsonCount(10, 'hpp_table.data');

        $firstHppRow = $calcPage1->json('hpp_table.data.0');
        $this->assertEqualsWithDelta(
            round($firstHppRow['stock'] * $firstHppRow['hpp_amount'], 2),
            $firstHppRow['trapped_capital'],
            0.01
        );
        $this->assertEqualsWithDelta(
            round($firstHppRow['hpp_amount'] + $firstHppRow['packaging_cost'], 2),
            $firstHppRow['unit_hpp'],
            0.01
        );

        $this->actingAs($user)
            ->getJson('/api/pricing-calculator?search=Produk%20Uji%20Paginasi&status=UNLIST&page=1&per_page=10')
            ->assertOk()
            ->assertJsonPath('hpp_table.total', 1)
            ->assertJsonCount(1, 'hpp_table.data')
            ->assertJsonPath('hpp_table.data.0.sku', 'GF-PAGE-12');
    }

    public function test_connected_shopee_failure_list_rejects_price_and_stock_updates_without_local_mutation(): void
    {
        $user = User::query()->firstOrFail();

        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
        ]);

        $connectedShop = ShopeeShop::query()->create([
            'shop_id' => 778899,
            'shop_name' => 'Gesi Fresh Live Reject Test',
            'region' => 'ID',
            'status' => 'connected',
            'access_token' => 'live_access_tok',
            'refresh_token' => 'live_refresh_tok',
            'token_expires_at' => now()->addHours(2),
            'refresh_token_expires_at' => now()->addDays(20),
        ]);

        $product = Product::query()->create([
            'shopee_shop_id' => $connectedShop->id,
            'shopee_item_id' => 8801,
            'item_name' => 'Kiwi Zespri Promo',
            'item_sku' => 'GF-KIWI-01',
            'status' => 'NORMAL',
            'has_model' => false,
            'total_sold_shopee' => 10,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'shopee_model_id' => 0,
            'sku' => 'GF-KIWI-01',
            'variant_name' => 'Standar',
            'original_price' => 45000,
            'current_price' => 42000,
            'stock' => 25,
            'hpp_amount' => 25000,
            'packaging_cost' => 1500,
            'target_margin_percent' => 15,
        ]);

        Http::fake([
            '*/api/v2/product/update_price*' => Http::response([
                'error' => '',
                'message' => '',
                'response' => [
                    'failure_list' => [
                        ['model_id' => 0, 'failed_reason' => 'Item is in promotion'],
                    ],
                ],
            ]),
            '*/api/v2/product/update_stock*' => Http::sequence()
                ->push([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'failure_list' => [
                            ['model_id' => 0, 'failed_reason' => 'Stock below reserved count'],
                        ],
                    ],
                ])
                ->push([
                    'error' => '',
                    'message' => '',
                    'response' => [
                        'failure_list' => [],
                    ],
                ]),
        ]);

        $priceReject = $this->actingAs($user)
            ->patchJson("/api/variants/{$variant->id}/price", ['original_price' => 49000])
            ->assertStatus(422);
        $this->assertStringContainsString('Item is in promotion', (string) $priceReject->json('message'));

        $pricingReject = $this->actingAs($user)
            ->patchJson("/api/variants/{$variant->id}/pricing", [
                'original_price' => 49000,
                'hpp_amount' => 28000,
                'packaging_cost' => 2000,
                'target_margin_percent' => 20,
            ])
            ->assertStatus(422);
        $this->assertStringContainsString('Item is in promotion', (string) $pricingReject->json('message'));

        $stockReject = $this->actingAs($user)
            ->patchJson("/api/variants/{$variant->id}/stock", ['stock' => 30])
            ->assertStatus(422);
        $this->assertStringContainsString('Stock below reserved count', (string) $stockReject->json('message'));

        $variant->refresh();
        $this->assertSame(45000.0, (float) $variant->original_price);
        $this->assertSame(25000.0, (float) $variant->hpp_amount);
        $this->assertSame(25, (int) $variant->stock);

        $this->actingAs($user)
            ->patchJson("/api/variants/{$variant->id}/stock", ['stock' => 30])
            ->assertOk()
            ->assertJsonPath('pushed_to_shopee', true)
            ->assertJsonPath('variant.stock', 30);

        $this->assertSame(30, (int) $variant->fresh()->stock);
    }

    public function test_orders_status_counts_demo_sync_error_and_shipping_label_pdf(): void
    {
        $user = User::query()->firstOrFail();
        $demoShop = ShopeeShop::query()->where('status', 'demo')->firstOrFail();

        $totalShopOrders = Order::query()->where('shopee_shop_id', $demoShop->id)->count();
        $readyCount = Order::query()->where('shopee_shop_id', $demoShop->id)->where('order_status', 'READY_TO_SHIP')->count();

        $this->actingAs($user)
            ->getJson('/api/orders?order_status=READY_TO_SHIP')
            ->assertOk()
            ->assertJsonPath('orders.total', $readyCount)
            ->assertJsonPath('status_counts.ALL', $totalShopOrders)
            ->assertJsonPath('status_counts.READY_TO_SHIP', $readyCount)
            ->assertJsonStructure([
                'status_counts' => ['ALL', 'READY_TO_SHIP', 'PROCESSED', 'SHIPPED', 'COMPLETED', 'CANCELLED'],
            ]);

        // Unconnected shop order sync surfaces HTTP 422 cleanly instead of 500
        $unconnectedSync = $this->actingAs($user)
            ->postJson('/api/orders/sync', ['days' => 15])
            ->assertStatus(422);
        $this->assertStringContainsString('belum terhubung', strtolower((string) $unconnectedSync->json('message')));

        // Cancelled order has no shipping label
        $cancelledOrder = Order::query()->where('shopee_shop_id', $demoShop->id)->where('order_status', 'CANCELLED')->first();
        if (! $cancelledOrder) {
            $cancelledOrder = Order::query()->create([
                'shopee_shop_id' => $demoShop->id,
                'shopee_order_sn' => '261206CANCEL01',
                'order_status' => 'CANCELLED',
                'internal_fulfillment_status' => 'CANCELLED',
                'total_amount' => 15000,
                'order_created_at' => now(),
            ]);
        }
        $this->actingAs($user)
            ->getJson("/api/orders/{$cancelledOrder->id}/shipping-label")
            ->assertStatus(422);

        // Printable demo order returns valid PDF and promotes UNPROCESSED -> LABEL_PRINTED
        $readyOrder = Order::query()
            ->where('shopee_shop_id', $demoShop->id)
            ->where('order_status', 'READY_TO_SHIP')
            ->firstOrFail();
        $readyOrder->update(['internal_fulfillment_status' => 'UNPROCESSED']);

        $labelRes = $this->actingAs($user)
            ->get("/api/orders/{$readyOrder->id}/shipping-label")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $pdfBody = $labelRes->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdfBody);
        $this->assertStringContainsString('%%EOF', $pdfBody);
        $this->assertStringContainsString($readyOrder->shopee_order_sn, $pdfBody);
        $this->assertSame('LABEL_PRINTED', $readyOrder->fresh()->internal_fulfillment_status);

        // Re-printing an already PACKED order does not downgrade internal status
        $readyOrder->update(['internal_fulfillment_status' => 'PACKED']);
        $this->actingAs($user)->get("/api/orders/{$readyOrder->id}/shipping-label")->assertOk();
        $this->assertSame('PACKED', $readyOrder->fresh()->internal_fulfillment_status);

        // Connected Shopee shop polls shipping document status and streams Shopee PDF
        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
        ]);

        $connectedShop = ShopeeShop::query()->create([
            'shop_id' => 667788,
            'shop_name' => 'Gesi Fresh Live Label',
            'region' => 'ID',
            'status' => 'connected',
            'access_token' => 'live_access_tok',
            'refresh_token' => 'live_refresh_tok',
            'token_expires_at' => now()->addHours(2),
            'refresh_token_expires_at' => now()->addDays(20),
        ]);

        $liveOrder = Order::query()->create([
            'shopee_shop_id' => $connectedShop->id,
            'shopee_order_sn' => '261206LIVEAWB1',
            'order_status' => 'PROCESSED',
            'internal_fulfillment_status' => 'PACKED',
            'shipping_carrier' => 'Shopee Express Instant',
            'tracking_number' => 'SPXID001122',
            'total_amount' => 50000,
            'order_created_at' => now(),
        ]);

        Http::fake([
            '*/api/v2/logistics/create_shipping_document*' => Http::response(['response' => ['result_list' => []]]),
            '*/api/v2/logistics/get_shipping_document_result*' => Http::sequence()
                ->push(['response' => ['result_list' => [['order_sn' => '261206LIVEAWB1', 'status' => 'PROCESSING']]]])
                ->push(['response' => ['result_list' => [['order_sn' => '261206LIVEAWB1', 'status' => 'PROCESSING']]]])
                ->push(['response' => ['result_list' => [['order_sn' => '261206LIVEAWB1', 'status' => 'PROCESSING']]]])
                ->push(['response' => ['result_list' => [['order_sn' => '261206LIVEAWB1', 'status' => 'PROCESSING']]]])
                ->push(['response' => ['result_list' => [['order_sn' => '261206LIVEAWB1', 'status' => 'READY']]]])
                ->push(['response' => ['result_list' => [['order_sn' => '261206LIVEAWB1', 'status' => 'READY']]]]),
            '*/api/v2/logistics/download_shipping_document*' => Http::sequence()
                ->push(['error' => 'document_not_ready'])
                ->push('%PDF-1.4 LIVE SHOPEE AWB BYTES %%EOF', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $liveOrder->update(['internal_fulfillment_status' => 'UNPROCESSED']);
        $this->actingAs($user)->getJson("/api/orders/{$liveOrder->id}/shipping-label")->assertUnprocessable();
        Http::assertNotSent(fn (HttpClientRequest $request) => str_contains($request->url(), '/download_shipping_document'));
        $this->assertSame('UNPROCESSED', $liveOrder->fresh()->internal_fulfillment_status);
        $this->getJson("/api/orders/{$liveOrder->id}/shipping-label")->assertUnprocessable();
        $this->assertSame('UNPROCESSED', $liveOrder->fresh()->internal_fulfillment_status);
        $livePdfRes = $this->actingAs($user)
            ->get("/api/orders/{$liveOrder->id}/shipping-label")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4 LIVE SHOPEE AWB BYTES %%EOF', $livePdfRes->getContent());
        $this->assertSame('LABEL_PRINTED', $liveOrder->fresh()->internal_fulfillment_status);
    }

    public function test_connected_ship_handles_pickup_dropoff_tracking_and_syncs_internal_handed_over(): void
    {
        $user = User::query()->firstOrFail();

        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
        ]);

        $connectedShop = ShopeeShop::query()->create([
            'shop_id' => 445566,
            'shop_name' => 'Gesi Fresh Live Logistics',
            'region' => 'ID',
            'status' => 'connected',
            'access_token' => 'live_access_tok',
            'refresh_token' => 'live_refresh_tok',
            'token_expires_at' => now()->addHours(2),
            'refresh_token_expires_at' => now()->addDays(20),
        ]);

        $pickupOrder = Order::query()->create([
            'shopee_shop_id' => $connectedShop->id,
            'shopee_order_sn' => '261206PICKUP1',
            'order_status' => 'READY_TO_SHIP',
            'internal_fulfillment_status' => 'UNPROCESSED',
            'shipping_carrier' => 'Shopee Express Instant',
            'total_amount' => 45000,
            'order_created_at' => now(),
        ]);

        $dropoffOrder = Order::query()->create([
            'shopee_shop_id' => $connectedShop->id,
            'shopee_order_sn' => '261206DROPOFF1',
            'order_status' => 'READY_TO_SHIP',
            'internal_fulfillment_status' => 'UNPROCESSED',
            'shipping_carrier' => 'JNE Reguler',
            'total_amount' => 60000,
            'order_created_at' => now(),
        ]);

        Http::fake([
            '*/api/v2/logistics/get_shipping_parameter*' => function (HttpClientRequest $req) {
                if (str_contains($req->url(), '261206PICKUP1')) {
                    return Http::response([
                        'response' => [
                            'info_needed' => ['pickup' => ['address_id', 'pickup_time_id']],
                            'pickup' => [
                                'address_list' => [
                                    ['address_id' => 111, 'address_flag' => ['other']],
                                    [
                                        'address_id' => 222,
                                        'address_flag' => ['pickup_address', 'default_address'],
                                        'time_slot_list' => [['pickup_time_id' => 'SLOT-PAGI-01']],
                                    ],
                                ],
                            ],
                        ],
                    ]);
                }

                return Http::response([
                    'response' => [
                        'info_needed' => ['dropoff' => ['branch_id', 'sender_real_name']],
                        'dropoff' => [
                            'branch_list' => [['branch_id' => 9876]],
                        ],
                    ],
                ]);
            },
            '*/api/v2/logistics/ship_order*' => Http::response(['response' => []]),
            '*/api/v2/logistics/get_tracking_number*' => function (HttpClientRequest $req) {
                if (str_contains($req->url(), '261206PICKUP1')) {
                    return Http::response(['response' => ['tracking_number' => 'SPXID-PICKUP-999']]);
                }

                return Http::response(['response' => ['tracking_number' => '']]);
            },
            '*/api/v2/order/get_order_detail*' => function (HttpClientRequest $req) {
                if (str_contains($req->url(), '261206DROPOFF1')) {
                    return Http::response([
                        'response' => [
                            'order_list' => [[
                                'order_sn' => '261206DROPOFF1',
                                'order_status' => 'SHIPPED',
                                'shipping_carrier' => 'JNE Reguler',
                                'tracking_no' => 'JNE-AWB-777',
                                'total_amount' => 60000,
                                'item_list' => [],
                            ]],
                        ],
                    ]);
                }

                return Http::response(['response' => ['order_list' => []]]);
            },
        ]);

        $this->actingAs($user)
            ->postJson("/api/orders/{$pickupOrder->id}/ship")
            ->assertOk()
            ->assertJsonPath('order.order_status', 'PROCESSED')
            ->assertJsonPath('order.internal_fulfillment_status', 'PACKED')
            ->assertJsonPath('order.tracking_number', 'SPXID-PICKUP-999');

        $this->actingAs($user)
            ->postJson("/api/orders/{$dropoffOrder->id}/ship")
            ->assertOk()
            ->assertJsonPath('order.order_status', 'PROCESSED')
            ->assertJsonPath('order.tracking_number', 'JNE-AWB-777');

        Http::assertSent(function (HttpClientRequest $req): bool {
            if (! str_contains($req->url(), '/api/v2/logistics/ship_order')) {
                return false;
            }
            $data = $req->data();
            if (($data['order_sn'] ?? null) === '261206PICKUP1') {
                return ($data['pickup']['address_id'] ?? null) === 222
                    && ($data['pickup']['pickup_time_id'] ?? null) === 'SLOT-PAGI-01';
            }
            if (($data['order_sn'] ?? null) === '261206DROPOFF1') {
                return ($data['dropoff']['branch_id'] ?? null) === 9876
                    && ($data['dropoff']['sender_real_name'] ?? null) === 'Gesi Fresh Live Logistics';
            }

            return false;
        });

        // When Shopee updates order_status to PROCESSED from Seller Centre, UNPROCESSED becomes PACKED
        $syncService = app(ShopeeSyncService::class);
        $externalProcessed = $syncService->upsertOrderFromDetail($connectedShop, [
            'order_sn' => '261206EXTPROC1',
            'order_status' => 'PROCESSED',
            'shipping_carrier' => 'SiCepat Reguler',
            'tracking_no' => 'SCP001122',
            'total_amount' => 38000,
            'item_list' => [],
        ]);
        $this->assertSame('PACKED', $externalProcessed->internal_fulfillment_status);

        // When Shopee updates order_status to SHIPPED, local internal_fulfillment_status automatically becomes HANDED_OVER
        $updated = $syncService->upsertOrderFromDetail($connectedShop, [
            'order_sn' => '261206PICKUP1',
            'order_status' => 'SHIPPED',
            'shipping_carrier' => 'Shopee Express Instant',
            'tracking_no' => '',
            'total_amount' => 45000,
            'item_list' => [],
        ]);

        $this->assertSame('SHIPPED', $updated->order_status);
        $this->assertSame('HANDED_OVER', $updated->internal_fulfillment_status);
        $this->assertSame('SPXID-PICKUP-999', $updated->tracking_number);

        // Cancelled status from Shopee automatically updates internal_fulfillment_status to CANCELLED
        $cancelled = $syncService->upsertOrderFromDetail($connectedShop, [
            'order_sn' => '261206DROPOFF1',
            'order_status' => 'CANCELLED',
            'total_amount' => 60000,
            'item_list' => [],
        ]);
        $this->assertSame('CANCELLED', $cancelled->internal_fulfillment_status);
    }

    public function test_strategy_analytics_uses_variant_fee_schema_and_actual_escrow_allocation(): void
    {
        $user = User::query()->firstOrFail();

        $shop = ShopeeShop::query()->create([
            'shop_id' => 334455,
            'shop_name' => 'Gesi Fresh Strategy Test',
            'region' => 'ID',
            'status' => 'connected',
            'access_token' => 'tok',
            'refresh_token' => 'ref',
            'token_expires_at' => now()->addHours(2),
            'refresh_token_expires_at' => now()->addDays(20),
        ]);

        $productA = Product::query()->create([
            'shopee_shop_id' => $shop->id,
            'shopee_item_id' => 55001,
            'item_name' => 'Produk Skema Khusus',
            'status' => 'NORMAL',
            'has_model' => false,
            'total_sold_shopee' => 2,
        ]);

        // Custom fee schema: 10% commission + Rp 1,000 fixed fee per order
        $variantSchema = ProductVariant::query()->create([
            'product_id' => $productA->id,
            'shopee_model_id' => 0,
            'sku' => 'STRAT-SCH-01',
            'variant_name' => 'Standar',
            'original_price' => 50000,
            'current_price' => 50000,
            'stock' => 20,
            'hpp_amount' => 30000,
            'packaging_cost' => 0,
            'target_margin_percent' => 15,
            'shopee_fee_schema' => [
                'commission_rate' => 10.0,
                'fixed_fee_per_order' => 1000.0,
                'program_fees' => [],
            ],
        ]);

        $productB = Product::query()->create([
            'shopee_shop_id' => $shop->id,
            'shopee_item_id' => 55002,
            'item_name' => 'Produk Escrow Aktual',
            'status' => 'NORMAL',
            'has_model' => false,
            'total_sold_shopee' => 1,
        ]);

        // No custom schema on variantB; relies on actual OrderFinancial escrow allocation
        $variantActual = ProductVariant::query()->create([
            'product_id' => $productB->id,
            'shopee_model_id' => 0,
            'sku' => 'STRAT-ACT-02',
            'variant_name' => 'Standar',
            'original_price' => 100000,
            'current_price' => 100000,
            'stock' => 10,
            'hpp_amount' => 60000,
            'packaging_cost' => 0,
            'target_margin_percent' => 15,
        ]);

        $order = Order::query()->create([
            'shopee_shop_id' => $shop->id,
            'shopee_order_sn' => '261206STRAT01',
            'order_status' => 'COMPLETED',
            'internal_fulfillment_status' => 'HANDED_OVER',
            'total_amount' => 200000,
            'order_created_at' => now(),
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_variant_id' => $variantSchema->id,
            'shopee_item_id' => 55001,
            'shopee_model_id' => 0,
            'sku_snapshot' => 'STRAT-SCH-01',
            'item_name_snapshot' => 'Produk Skema Khusus',
            'variant_name_snapshot' => 'Standar',
            'quantity' => 2,
            'original_price' => 50000,
            'selling_price' => 50000,
            'hpp_snapshot' => 30000,
            'packaging_cost_snapshot' => 0,
        ]);

        OrderItem::query()->create([
            'order_id' => $order->id,
            'product_variant_id' => $variantActual->id,
            'shopee_item_id' => 55002,
            'shopee_model_id' => 0,
            'sku_snapshot' => 'STRAT-ACT-02',
            'item_name_snapshot' => 'Produk Escrow Aktual',
            'variant_name_snapshot' => 'Standar',
            'quantity' => 1,
            'original_price' => 100000,
            'selling_price' => 100000,
            'hpp_snapshot' => 60000,
            'packaging_cost_snapshot' => 0,
        ]);

        // Real escrow: 190,000 (95% of 200,000) -> 5% effective deduction, NOT flat 14%
        OrderFinancial::query()->create([
            'order_id' => $order->id,
            'seller_gross_sales' => 200000,
            'escrow_amount' => 190000,
            'commission_fee' => 8000,
            'service_fee' => 2000,
            'seller_transaction_fee' => 0,
            'campaign_fee' => 0,
            'voucher_from_seller' => 0,
            'total_hpp' => 120000,
            'gross_profit' => 70000,
            'is_estimated' => false,
        ]);

        $res = $this->actingAs($user)
            ->getJson('/api/analytics/strategy?days=30')
            ->assertOk();

        $quadrant = collect($res->json('strategy.product_quadrant'))->keyBy('variant_id');

        // Variant A: revenue=100,000, hpp=60,000, schema fee=10%+1000 => escrow=89,000 => margin=(89000-60000)/100000 = 29%
        $this->assertEqualsWithDelta(29.0, $quadrant[$variantSchema->id]['estimated_margin_percent'], 0.01);

        // Variant B: revenue=100,000, hpp=60,000, allocated actual escrow=95,000 => margin=(95000-60000)/100000 = 35%
        $this->assertEqualsWithDelta(35.0, $quadrant[$variantActual->id]['estimated_margin_percent'], 0.01);
    }

    public function test_shopee_settings_auth_url_validation_callback_failure_and_scoped_webhooks(): void
    {
        $user = User::query()->firstOrFail();

        // Missing credentials return HTTP 422 cleanly instead of 500
        config([
            'shopee.partner_id' => '',
            'shopee.partner_key' => '',
            'shopee.frontend_url' => 'http://localhost:5173',
        ]);

        $this->actingAs($user)
            ->getJson('/api/shopee/auth-url')
            ->assertStatus(422);

        // Failed OAuth token exchange redirects cleanly back to Settings error state
        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
        ]);

        Http::fake([
            '*/api/v2/auth/token/get*' => Http::response([
                'error' => 'error_auth',
                'message' => 'Invalid code',
            ], 400),
        ]);

        $state = $this->startShopeeAuthorization($user);
        $this->get('/api/shopee/callback?code=expired_code&shop_id=555666&state='.$state)
            ->assertRedirect('http://localhost:5173/settings?shopee=error&reason=token_exchange_failed');

        // Webhook logs in /api/shopee/status are scoped strictly to the active shop's shop_id
        $activeShop = ShopeeShop::query()->firstOrFail();
        WebhookEvent::query()->create([
            'shopee_shop_id' => $activeShop->shop_id,
            'event_code' => 3,
            'event_name' => 'order_status_push',
            'order_sn' => '261207MINE01',
            'payload' => ['shop_id' => $activeShop->shop_id],
            'status' => 'processed',
            'received_at' => now(),
        ]);

        WebhookEvent::query()->create([
            'shopee_shop_id' => 111222333,
            'event_code' => 3,
            'event_name' => 'order_status_push',
            'order_sn' => '261207OTHER01',
            'payload' => ['shop_id' => 111222333],
            'status' => 'processed',
            'received_at' => now(),
        ]);

        $statusRes = $this->actingAs($user)
            ->getJson('/api/shopee/status')
            ->assertOk();

        $orderSns = collect($statusRes->json('recent_webhooks'))->pluck('order_sn')->all();
        $this->assertContains('261207MINE01', $orderSns);
        $this->assertNotContains('261207OTHER01', $orderSns);
    }

    public function test_go_live_webhook_tracking_revocation_and_refresh_token_guards(): void
    {
        $user = User::query()->firstOrFail();

        // Demo shop refresh-token returns HTTP 422 cleanly instead of 500
        $this->actingAs($user)
            ->postJson('/api/shopee/refresh-token')
            ->assertStatus(422);

        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
        ]);

        $connectedShop = ShopeeShop::query()->create([
            'shop_id' => 223344,
            'shop_name' => 'Gesi Fresh Live Webhooks',
            'region' => 'ID',
            'status' => 'connected',
            'access_token' => 'tok_old',
            'refresh_token' => 'ref_old',
            'token_expires_at' => now()->addHours(2),
            'refresh_token_expires_at' => now()->addDays(20),
        ]);

        Http::fake([
            '*/api/v2/auth/access_token/get*' => Http::response([
                'access_token' => 'tok_new',
                'refresh_token' => 'ref_new',
                'expire_in' => 14400,
            ]),
            '*/api/v2/order/get_order_detail*' => Http::response([
                'response' => [
                    'order_list' => [[
                        'order_sn' => '261207TRACK01',
                        'order_status' => 'PROCESSED',
                        'shipping_carrier' => 'Shopee Express',
                        'tracking_no' => 'SPX-WEBHOOK-555',
                        'total_amount' => 45000,
                        'item_list' => [],
                    ]],
                ],
            ]),
        ]);

        // Refresh token endpoint succeeds when connected
        $this->actingAs($user)
            ->postJson('/api/shopee/refresh-token')
            ->assertOk()
            ->assertJsonStructure(['message', 'token_expires_at']);
        $this->assertSame('tok_new', $connectedShop->fresh()->access_token);

        // Code 4 (order_trackingno_push) updates tracking number automatically
        $trackingEvent = WebhookEvent::query()->create([
            'shopee_shop_id' => $connectedShop->shop_id,
            'event_code' => 4,
            'event_name' => 'order_trackingno_push',
            'order_sn' => '261207TRACK01',
            'payload' => [
                'shop_id' => $connectedShop->shop_id,
                'code' => 4,
                'data' => ['order_sn' => '261207TRACK01'],
            ],
            'status' => 'pending',
            'received_at' => now(),
        ]);

        (new ProcessShopeeWebhookJob($trackingEvent->id))->handle(
            app(ShopeeClient::class),
            app(ShopeeSyncService::class),
            app(FeeDriftDetectorService::class),
        );

        $syncedOrder = Order::query()->where('shopee_order_sn', '261207TRACK01')->firstOrFail();
        $this->assertSame('SPX-WEBHOOK-555', $syncedOrder->tracking_number);
        $this->assertSame('PACKED', $syncedOrder->internal_fulfillment_status);

        // Code 2 (shop_authorization_canceled_push) marks shop disconnected
        $revokeEvent = WebhookEvent::query()->create([
            'shopee_shop_id' => $connectedShop->shop_id,
            'event_code' => 2,
            'event_name' => 'shop_authorization_canceled_push',
            'payload' => [
                'shop_id' => $connectedShop->shop_id,
                'code' => 2,
            ],
            'status' => 'pending',
            'received_at' => now(),
        ]);

        (new ProcessShopeeWebhookJob($revokeEvent->id))->handle(
            app(ShopeeClient::class),
            app(ShopeeSyncService::class),
            app(FeeDriftDetectorService::class),
        );

        $this->assertSame('disconnected', $connectedShop->fresh()->status);
    }

    public function test_dashboard_alerts_sync_with_orders_and_products_low_stock_filters(): void
    {
        $user = User::query()->firstOrFail();
        $demoShop = ShopeeShop::query()->where('status', 'demo')->firstOrFail();

        // Add an older READY_TO_SHIP order from last month so cross-month counts stay synchronized
        Order::query()->create([
            'shopee_shop_id' => $demoShop->id,
            'shopee_order_sn' => '261130OLDREADY01',
            'order_status' => 'READY_TO_SHIP',
            'internal_fulfillment_status' => 'UNPROCESSED',
            'total_amount' => 35000,
            'order_created_at' => now()->subDays(40),
        ]);

        // Set exact stock test cases: one low stock (3), one edge threshold (5), one safe (6), one zero
        $variants = ProductVariant::query()
            ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $demoShop->id)->where('status', 'NORMAL'))
            ->take(3)
            ->get();

        $variants[0]->update(['stock' => 3]);
        $variants[1]->update(['stock' => ProductVariant::LOW_STOCK_THRESHOLD]);
        $variants[2]->update(['stock' => ProductVariant::LOW_STOCK_THRESHOLD + 1]);

        $expectedReady = Order::query()
            ->where('shopee_shop_id', $demoShop->id)
            ->where('order_status', 'READY_TO_SHIP')
            ->count();
        $expectedProcessed = Order::query()
            ->where('shopee_shop_id', $demoShop->id)
            ->where('order_status', 'PROCESSED')
            ->count();
        $expectedLowStock = ProductVariant::query()
            ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $demoShop->id))
            ->whereBetween('stock', [1, ProductVariant::LOW_STOCK_THRESHOLD])
            ->count();
        $expectedOutOfStock = ProductVariant::query()
            ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $demoShop->id))
            ->where('stock', '<=', 0)
            ->count();

        $dashboard = $this->actingAs($user)
            ->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('alerts.ready_to_ship_count', $expectedReady)
            ->assertJsonPath('alerts.processed_orders_count', $expectedProcessed)
            ->assertJsonPath('alerts.low_stock_threshold', 5)
            ->assertJsonPath('alerts.low_stock_count', $expectedLowStock)
            ->assertJsonPath('alerts.out_of_stock_count', $expectedOutOfStock);

        $this->assertGreaterThanOrEqual(2, $dashboard->json('alerts.low_stock_count'));
        $this->assertGreaterThanOrEqual(1, $dashboard->json('alerts.out_of_stock_count'));

        // Orders READY_TO_SHIP total matches dashboard alerts.ready_to_ship_count exactly
        $this->actingAs($user)
            ->getJson('/api/orders?order_status=READY_TO_SHIP')
            ->assertOk()
            ->assertJsonPath('orders.total', $expectedReady)
            ->assertJsonPath('status_counts.READY_TO_SHIP', $expectedReady);

        // Products LOW_STOCK filter returns only 1..5 items (never 0 or > 5), and status_counts has 3 Shopee listing options
        $lowRes = $this->actingAs($user)
            ->getJson('/api/products?stock_status=LOW_STOCK&per_page=50')
            ->assertOk()
            ->assertJsonPath('low_stock_threshold', 5)
            ->assertJsonPath('stock_counts.LOW_STOCK', $expectedLowStock)
            ->assertJsonPath('stock_counts.OUT_OF_STOCK', $expectedOutOfStock)
            ->assertJsonPath('items.total', $expectedLowStock)
            ->assertJsonMissingPath('status_counts.SOLDOUT')
            ->assertJsonStructure([
                'status_counts' => ['ALL', 'NORMAL', 'UNLIST'],
            ]);

        foreach ($lowRes->json('items.data') as $row) {
            $this->assertGreaterThanOrEqual(1, $row['stock']);
            $this->assertLessThanOrEqual(5, $row['stock']);
        }

        // Active 0-stock items stay NORMAL listing status so NORMAL + OUT_OF_STOCK never collides
        $variants[0]->load('product');
        $this->actingAs($user)
            ->patchJson("/api/variants/{$variants[0]->id}/stock", ['stock' => 0])
            ->assertOk()
            ->assertJsonPath('variant.stock', 0);
        $this->assertSame('NORMAL', $variants[0]->product->fresh()->status);

        $this->actingAs($user)
            ->getJson('/api/products?status=NORMAL&stock_status=OUT_OF_STOCK&per_page=50')
            ->assertOk()
            ->assertJsonPath('items.total', $expectedOutOfStock + 1);

        $this->actingAs($user)
            ->patchJson("/api/variants/{$variants[0]->id}/stock", ['stock' => 4])
            ->assertOk()
            ->assertJsonPath('variant.stock', 4);
        $this->assertSame('NORMAL', $variants[0]->product->fresh()->status);

        // Custom date range & single-date filtering work on Dashboard and reject reversed dates (422)
        $targetDate = now('Asia/Jakarta')->subDays(2)->toDateString();
        $singleDayDash = $this->actingAs($user)
            ->getJson("/api/dashboard?granularity=day&from={$targetDate}&to={$targetDate}")
            ->assertOk()
            ->assertJsonPath('period.from', $targetDate)
            ->assertJsonPath('period.to', $targetDate)
            ->assertJsonPath('period.days', 1)
            ->assertJsonPath('period.is_custom', true)
            ->assertJsonPath('period_summary.period.from', $targetDate)
            ->assertJsonPath('period_summary.period.to', $targetDate);
        $this->assertGreaterThan(0, (int) $singleDayDash->json('period_summary.total_orders'));

        $fromDate = now('Asia/Jakarta')->subDays(5)->toDateString();
        $toDate = now('Asia/Jakarta')->subDays(3)->toDateString();
        $this->actingAs($user)
            ->getJson("/api/dashboard?granularity=day&from={$toDate}&to={$fromDate}")
            ->assertStatus(422);
    }

    public function test_sync_products_backfills_unlinked_order_items_for_newly_added_shopee_products(): void
    {
        $user = User::query()->firstOrFail();

        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
        ]);

        ShopeeShop::query()->where('status', 'connected')->update(['status' => 'demo']);

        $connectedShop = ShopeeShop::query()->create([
            'shop_id' => 665544,
            'shop_name' => 'Gesi Fresh Backfill Test',
            'region' => 'ID',
            'status' => 'connected',
            'access_token' => 'live_tok',
            'refresh_token' => 'live_ref',
            'token_expires_at' => now()->addHours(2),
            'refresh_token_expires_at' => now()->addDays(20),
        ]);

        // 1. Order arrives via webhook BEFORE syncProducts imports item 991001
        $syncService = app(ShopeeSyncService::class);
        $order = $syncService->upsertOrderFromDetail($connectedShop, [
            'order_sn' => '261207NEWITEM01',
            'order_status' => 'READY_TO_SHIP',
            'total_amount' => 70000,
            'create_time' => now('Asia/Jakarta')->timestamp,
            'item_list' => [[
                'item_id' => 991001,
                'model_id' => 0,
                'item_sku' => 'GF-MELON-NEW',
                'item_name' => 'Melon Madu Baru',
                'model_quantity_purchased' => 2,
                'model_original_price' => 35000,
                'model_discounted_price' => 35000,
            ]],
        ]);

        $orderItem = $order->items()->firstOrFail();
        $this->assertNull($orderItem->product_variant_id);

        // 2. syncProducts subsequently runs and pulls item 991001
        Http::fake([
            '*/api/v2/product/get_item_list*' => Http::sequence()
                ->push([
                    'response' => [
                        'item' => [['item_id' => 991001]],
                        'has_next_page' => false,
                    ],
                ])
                ->push([
                    'response' => [
                        'item' => [],
                        'has_next_page' => false,
                    ],
                ]),
            '*/api/v2/product/get_item_base_info*' => Http::response([
                'response' => [
                    'item_list' => [[
                        'item_id' => 991001,
                        'item_name' => 'Melon Madu Baru',
                        'item_sku' => 'GF-MELON-NEW',
                        'item_status' => 'NORMAL',
                        'has_model' => false,
                        'price_info' => [['original_price' => 35000, 'current_price' => 35000]],
                        'stock_info_v2' => ['summary_info' => ['total_available_stock' => 14]],
                    ]],
                ],
            ]),
            '*/api/v2/product/get_item_extra_info*' => Http::response([
                'response' => [
                    'item_list' => [[
                        'item_id' => 991001,
                        'sale' => 2,
                        'views' => 25,
                        'likes' => 4,
                        'rating_star' => 5.0,
                    ]],
                ],
            ]),
        ]);

        $this->actingAs($user)
            ->postJson('/api/products/sync')
            ->assertOk()
            ->assertJsonPath('synced_count', 1);

        $variant = ProductVariant::query()
            ->whereHas('product', fn ($q) => $q->where('shopee_shop_id', $connectedShop->id)->where('shopee_item_id', 991001))
            ->firstOrFail();

        $this->assertSame($variant->id, $orderItem->fresh()->product_variant_id);

        // 3. Newly synced variant now reflects the 2 sold pcs from that earlier webhook order
        $this->actingAs($user)
            ->getJson('/api/products?search=Melon%20Madu%20Baru&days=30')
            ->assertOk()
            ->assertJsonPath('items.total', 1)
            ->assertJsonPath('items.data.0.qty_sold_period', 2);
    }

    public function test_brand_logo_requires_connected_shop_and_syncs_login_preview(): void
    {
        $user = User::query()->firstOrFail();

        // 1x1 transparent PNG
        $samplePng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        // 1. Before Shopee account is connected (demo state), public preview & user endpoint fall back to Shopee Seller
        $this->getJson('/api/brand-preview')
            ->assertOk()
            ->assertJsonPath('is_shopee_connected', false)
            ->assertJsonPath('brand_logo', null)
            ->assertJsonPath('shop_name', 'Shopee Seller');

        $this->actingAs($user)
            ->postJson('/api/shopee/logo', ['logo_data_url' => $samplePng])
            ->assertStatus(422);

        $this->actingAs($user)
            ->deleteJson('/api/shopee/logo')
            ->assertStatus(422);

        // 2. Once a Shopee shop is connected, branding syncs across /api/brand-preview, /api/user, and /api/shopee/logo
        ShopeeShop::query()->create([
            'shop_id' => 99881122,
            'shop_name' => 'Gesi Fresh Live',
            'region' => 'ID',
            'status' => 'connected',
            'is_sandbox' => true,
            'access_token' => 'tok',
            'refresh_token' => 'ref',
            'token_expires_at' => now()->addHours(4),
            'refresh_token_expires_at' => now()->addDays(20),
            'auth_expires_at' => now()->addDays(300),
        ]);

        $this->actingAs($user)
            ->postJson('/api/shopee/logo', [
                'logo_data_url' => 'data:image/svg+xml;base64,PHN2Zy8+',
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->postJson('/api/shopee/logo', [
                'logo_data_url' => $samplePng,
            ])
            ->assertOk()
            ->assertJsonPath('is_shopee_connected', true)
            ->assertJsonPath('brand_logo', $samplePng)
            ->assertJsonPath('shop_name', 'Gesi Fresh Live');

        $this->getJson('/api/brand-preview')
            ->assertOk()
            ->assertJsonPath('is_shopee_connected', true)
            ->assertJsonPath('brand_logo', $samplePng)
            ->assertJsonPath('shop_name', 'Gesi Fresh Live');

        $this->actingAs($user)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('is_shopee_connected', true)
            ->assertJsonPath('brand_logo', $samplePng)
            ->assertJsonPath('shop_name', 'Gesi Fresh Live');

        $this->actingAs($user)
            ->getJson('/api/shopee/logo')
            ->assertOk()
            ->assertJsonPath('is_shopee_connected', true)
            ->assertJsonPath('brand_logo', $samplePng)
            ->assertJsonPath('shop_name', 'Gesi Fresh Live');

        $this->actingAs($user)
            ->deleteJson('/api/shopee/logo')
            ->assertOk()
            ->assertJsonPath('brand_logo', null);

        $this->getJson('/api/brand-preview')
            ->assertOk()
            ->assertJsonPath('is_shopee_connected', true)
            ->assertJsonPath('brand_logo', null)
            ->assertJsonPath('shop_name', 'Gesi Fresh Live');
    }

    public function test_sync_refreshes_connected_shopee_shop_name_and_exposes_it_in_brand_endpoints(): void
    {
        $user = User::query()->firstOrFail();

        ShopeeShop::query()->create([
            'shop_id' => 99220033,
            'shop_name' => 'Gesi Lama',
            'region' => 'ID',
            'status' => 'connected',
            'is_sandbox' => true,
            'access_token' => 'live_tok',
            'refresh_token' => 'live_ref',
            'token_expires_at' => now()->addHours(3),
            'refresh_token_expires_at' => now()->addDays(20),
            'auth_expires_at' => now()->addDays(300),
        ]);

        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
        ]);

        Http::fake([
            '*/api/v2/product/get_item_list*' => Http::response([
                'response' => ['item' => [], 'has_next_page' => false],
            ]),
            '*/api/v2/order/get_order_list*' => Http::response([
                'response' => ['order_list' => [], 'more' => false],
            ]),
            '*/api/v2/shop/get_shop_info*' => Http::sequence()
                ->push(['response' => ['shop_name' => 'Berkah Buah Baru', 'region' => 'ID']])
                ->push(['response' => ['shop_name' => 'Berkah Sayur Reborn', 'region' => 'ID']]),
        ]);

        $this->actingAs($user)
            ->postJson('/api/products/sync')
            ->assertOk();

        $this->actingAs($user)
            ->getJson('/api/shopee/logo')
            ->assertOk()
            ->assertJsonPath('shop_name', 'Berkah Buah Baru');

        $this->actingAs($user)
            ->postJson('/api/orders/sync', ['days' => 15])
            ->assertOk();

        $this->actingAs($user)
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('shop_name', 'Berkah Sayur Reborn');
    }

    public function test_sync_pulls_shopee_profile_logo_allows_manual_override_and_resets_to_shopee_logo(): void
    {
        $user = User::query()->firstOrFail();
        $samplePng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        ShopeeShop::query()->create([
            'shop_id' => 99445566,
            'shop_name' => 'Gesi Fresh Live',
            'region' => 'ID',
            'status' => 'connected',
            'is_sandbox' => true,
            'access_token' => 'live_tok',
            'refresh_token' => 'live_ref',
            'token_expires_at' => now()->addHours(3),
            'refresh_token_expires_at' => now()->addDays(20),
            'auth_expires_at' => now()->addDays(300),
        ]);

        config([
            'shopee.partner_id' => '998877',
            'shopee.partner_key' => 'test_partner_key_123',
            'shopee.api_base_url' => 'https://partner.test-stable.shopeemobile.com',
        ]);

        Http::fake([
            '*/api/v2/product/get_item_list*' => Http::response([
                'response' => ['item' => [], 'has_next_page' => false],
            ]),
            '*/api/v2/shop/get_shop_info*' => Http::response([
                'response' => ['shop_name' => 'Toko Gesi Official', 'region' => 'ID'],
            ]),
            '*/api/v2/shop/get_profile*' => Http::sequence()
                ->push(['response' => [
                    'shop_name' => 'Toko Gesi Official',
                    'shop_logo' => 'https://cf.shopee.co.id/file/shopee-logo-v1',
                ]])
                ->push(['response' => [
                    'shop_name' => 'Toko Gesi Official',
                    'shop_logo' => 'https://cf.shopee.co.id/file/shopee-logo-v2',
                ]]),
        ]);

        // 1. Sync pulls Shopee account logo automatically into Sidebar & Login preview
        $this->actingAs($user)
            ->postJson('/api/products/sync')
            ->assertOk();

        $this->getJson('/api/brand-preview')
            ->assertOk()
            ->assertJsonPath('is_shopee_connected', true)
            ->assertJsonPath('is_custom_logo', false)
            ->assertJsonPath('shopee_logo_url', 'https://cf.shopee.co.id/file/shopee-logo-v1')
            ->assertJsonPath('brand_logo', 'https://cf.shopee.co.id/file/shopee-logo-v1')
            ->assertJsonPath('shop_name', 'Toko Gesi Official');

        // 2. User uploads manual photo override -> both Sidebar & Login preview switch to manual photo
        $this->actingAs($user)
            ->postJson('/api/shopee/logo', ['logo_data_url' => $samplePng])
            ->assertOk()
            ->assertJsonPath('is_custom_logo', true)
            ->assertJsonPath('brand_logo', $samplePng)
            ->assertJsonPath('shopee_logo_url', 'https://cf.shopee.co.id/file/shopee-logo-v1');

        // 3. Subsequent Shopee sync updates shopee_logo_url WITHOUT overwriting manual photo
        $this->actingAs($user)
            ->postJson('/api/products/sync')
            ->assertOk();

        $this->getJson('/api/brand-preview')
            ->assertOk()
            ->assertJsonPath('is_custom_logo', true)
            ->assertJsonPath('brand_logo', $samplePng)
            ->assertJsonPath('shopee_logo_url', 'https://cf.shopee.co.id/file/shopee-logo-v2');

        // 4. Resetting custom logo restores the synced Shopee account logo automatically
        $this->actingAs($user)
            ->deleteJson('/api/shopee/logo')
            ->assertOk()
            ->assertJsonPath('is_custom_logo', false)
            ->assertJsonPath('brand_logo', 'https://cf.shopee.co.id/file/shopee-logo-v2');

        $this->getJson('/api/brand-preview')
            ->assertOk()
            ->assertJsonPath('is_custom_logo', false)
            ->assertJsonPath('brand_logo', 'https://cf.shopee.co.id/file/shopee-logo-v2');
    }
}
