<?php

namespace Tests\Unit;

use App\Models\ShopFeeConfig;
use App\Services\Analytics\PricingRecommenderService;
use App\Services\Shopee\ShopeeSignature;
use Tests\TestCase;

class PricingAndSignatureTest extends TestCase
{
    public function test_shopee_hmac_signatures_and_webhook_verification(): void
    {
        $sig = new ShopeeSignature();
        $partnerKey = 'secret_partner_key';

        $publicSign = $sig->signPublic('12345', '/api/v2/shop/auth_partner', 1700000000, $partnerKey);
        $this->assertSame(
            hash_hmac('sha256', '12345/api/v2/shop/auth_partner1700000000', $partnerKey),
            $publicSign,
        );

        $shopSign = $sig->signShop('12345', '/api/v2/order/get_order_list', 1700000000, 'tok_abc', 999, $partnerKey);
        $this->assertSame(
            hash_hmac('sha256', '12345/api/v2/order/get_order_list1700000000tok_abc999', $partnerKey),
            $shopSign,
        );

        $callback = 'https://example.com/api/webhooks/shopee';
        $rawBody = '{"code":3,"shop_id":999,"data":{"order_sn":"ORDER123"}}';
        $validSig = hash_hmac('sha256', $callback.'|'.$rawBody, $partnerKey);

        $this->assertTrue($sig->verifyWebhook($callback, $rawBody, $partnerKey, $validSig));
        $this->assertFalse($sig->verifyWebhook($callback, '{"code":3,"shop_id":999,"data":{"order_sn":"ORDER124"}}', $partnerKey, $validSig));
        $this->assertFalse($sig->verifyWebhook($callback, $rawBody, '', $validSig));
    }

    public function test_pricing_recommender_handles_mixed_percentage_and_fixed_fees(): void
    {
        $service = new PricingRecommenderService();
        $config = new ShopFeeConfig([
            'commission_rate' => 6.0,
            'service_fee_rate' => 4.5,
            'transaction_fee_rate' => 1.5,
            'ads_buffer_rate' => 2.0,
            'fixed_fee_per_order' => 1250.0,
            'extra_fees' => [['name' => 'Extra', 'type' => 'percent', 'value' => 1.0]], // total 15%
        ]);

        // Unit HPP = 20,000 + 2,500 = 22,500; Fee = 15% + Rp 1,250; Target margin = 20%
        // Unrounded price = (22500 + 1250) / (1 - 0.15 - 0.20) = 23750 / 0.65 = 36,538.46 -> ceil to 36,600
        $result = $service->recommend(20000, 2500, $config, 20);

        $this->assertSame(22500.0, $result['unit_hpp']);
        $this->assertSame(15.0, $result['fee_percent_rate']);
        $this->assertSame(1250.0, $result['fixed_fee_per_order']);
        $this->assertSame(28000.0, $result['break_even_price']); // ceil((23750 / 0.85) / 100)*100 = 28000
        $this->assertSame(36600.0, $result['recommended_price']);
        $this->assertArrayNotHasKey('strikethrough_price', $result);
        $this->assertArrayNotHasKey('promo_discount_percent', $result);
        $this->assertArrayNotHasKey('mode', $result);
        $this->assertFalse($result['simulation']['is_loss']);
        $this->assertGreaterThanOrEqual(20.0, $result['simulation']['net_margin_percent']);
    }
}
