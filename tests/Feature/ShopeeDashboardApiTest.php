<?php

namespace Tests\Feature;

use App\Jobs\ProcessShopeeWebhookJob;
use App\Models\FeeDriftAlert;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ShopeeShop;
use App\Models\ShopFeeConfig;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ShopeeDashboardApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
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
            ->assertJsonStructure(['products', 'ranking', 'status_counts']);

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
        $callbackRes = $this->get('/api/shopee/callback?code=authcode123&shop_id=555666');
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
}
