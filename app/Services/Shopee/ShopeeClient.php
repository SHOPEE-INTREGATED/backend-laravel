<?php

namespace App\Services\Shopee;

use App\Models\ShopeeShop;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ShopeeClient
{
    public function __construct(
        private readonly ShopeeSignature $signature,
    ) {}

    public function isConfigured(): bool
    {
        return ! empty(config('shopee.partner_id')) && ! empty(config('shopee.partner_key'));
    }

    public function buildAuthUrl(?string $redirectUri = null): string
    {
        $this->assertConfigured();

        $partnerId = (string) config('shopee.partner_id');
        $partnerKey = (string) config('shopee.partner_key');
        $path = '/api/v2/shop/auth_partner';
        $timestamp = time();
        $sign = $this->signature->signPublic($partnerId, $path, $timestamp, $partnerKey);
        $redirect = $redirectUri ?: (string) config('shopee.redirect_uri');

        $query = http_build_query([
            'partner_id' => (int) $partnerId,
            'timestamp' => $timestamp,
            'sign' => $sign,
            'redirect' => $redirect,
        ]);

        return rtrim((string) config('shopee.auth_base_url'), '/').$path.'?'.$query;
    }

    public function exchangeCodeForToken(string $code, int $shopId): array
    {
        return $this->postPublic('/api/v2/auth/token/get', [
            'code' => $code,
            'shop_id' => $shopId,
            'partner_id' => (int) config('shopee.partner_id'),
        ]);
    }

    public function refreshAccessToken(ShopeeShop $shop): ShopeeShop
    {
        if (! $shop->refresh_token) {
            throw new RuntimeException('Refresh token Shopee tidak tersedia.');
        }

        $data = $this->postPublic('/api/v2/auth/access_token/get', [
            'refresh_token' => $shop->refresh_token,
            'shop_id' => (int) $shop->shop_id,
            'partner_id' => (int) config('shopee.partner_id'),
        ]);

        $shop->update([
            'access_token' => $data['access_token'],
            'refresh_token' => $data['refresh_token'],
            'token_expires_at' => now()->addSeconds((int) ($data['expire_in'] ?? 14400)),
            'refresh_token_expires_at' => now()->addDays(30),
            'status' => 'connected',
        ]);

        return $shop->fresh();
    }

    public function ensureFreshToken(ShopeeShop $shop): ShopeeShop
    {
        if ($shop->status === 'demo' || ($shop->status !== 'connected' && ! $shop->access_token)) {
            throw new RuntimeException('Toko Shopee belum terhubung. Hubungkan toko Shopee Anda melalui menu Settings terlebih dahulu.');
        }

        if (! $shop->access_token) {
            throw new RuntimeException('Access token Shopee belum tersedia. Silakan otorisasi ulang toko.');
        }

        if ($shop->token_expires_at && $shop->token_expires_at->lte(now()->addMinutes(10))) {
            return $this->refreshAccessToken($shop);
        }

        return $shop;
    }

    public function getShopInfo(ShopeeShop $shop): array
    {
        return $this->requestShop('GET', $shop, '/api/v2/shop/get_shop_info');
    }

    public function getShopProfile(ShopeeShop $shop): array
    {
        return $this->requestShop('GET', $shop, '/api/v2/shop/get_profile');
    }

    public function getOrderList(
        ShopeeShop $shop,
        int $timeFrom,
        int $timeTo,
        string $cursor = '',
        int $pageSize = 50,
        string $timeRangeField = 'create_time',
    ): array {
        $query = array_filter([
            'time_range_field' => $timeRangeField,
            'time_from' => $timeFrom,
            'time_to' => $timeTo,
            'page_size' => min($pageSize, 100),
            'cursor' => $cursor !== '' ? $cursor : null,
        ], static fn ($v) => $v !== null);

        return $this->requestShop('GET', $shop, '/api/v2/order/get_order_list', $query);
    }

    public function getOrderDetail(ShopeeShop $shop, array $orderSnList): array
    {
        $fields = 'buyer_user_id,buyer_username,recipient_address,actual_shipping_fee,item_list,pay_time,shipping_carrier,tracking_no,total_amount';

        return $this->requestShop('GET', $shop, '/api/v2/order/get_order_detail', [
            'order_sn_list' => implode(',', $orderSnList),
            'response_optional_fields' => $fields,
        ]);
    }

    public function getEscrowDetail(ShopeeShop $shop, string $orderSn): array
    {
        return $this->requestShop('GET', $shop, '/api/v2/payment/get_escrow_detail', [
            'order_sn' => $orderSn,
        ]);
    }

    public function getItemList(
        ShopeeShop $shop,
        int $offset = 0,
        int $pageSize = 50,
        string $itemStatus = 'NORMAL',
    ): array {
        return $this->requestShop('GET', $shop, '/api/v2/product/get_item_list', [
            'offset' => $offset,
            'page_size' => min($pageSize, 100),
            'item_status' => $itemStatus,
        ]);
    }

    public function getItemBaseInfo(ShopeeShop $shop, array $itemIds): array
    {
        return $this->requestShop('GET', $shop, '/api/v2/product/get_item_base_info', [
            'item_id_list' => implode(',', $itemIds),
        ]);
    }

    public function getModelList(ShopeeShop $shop, int $itemId): array
    {
        return $this->requestShop('GET', $shop, '/api/v2/product/get_model_list', [
            'item_id' => $itemId,
        ]);
    }

    public function getItemExtraInfo(ShopeeShop $shop, array $itemIds): array
    {
        return $this->requestShop('GET', $shop, '/api/v2/product/get_item_extra_info', [
            'item_id_list' => implode(',', $itemIds),
        ]);
    }

    public function updateStock(ShopeeShop $shop, int $itemId, array $stockList): array
    {
        $result = $this->requestShop('POST', $shop, '/api/v2/product/update_stock', [], [
            'item_id' => $itemId,
            'stock_list' => $stockList,
        ]);

        return $this->assertNoFailureList($result, 'stok');
    }

    public function updatePrice(ShopeeShop $shop, int $itemId, array $priceList): array
    {
        $result = $this->requestShop('POST', $shop, '/api/v2/product/update_price', [], [
            'item_id' => $itemId,
            'price_list' => $priceList,
        ]);

        return $this->assertNoFailureList($result, 'harga');
    }

    public function getShippingParameter(ShopeeShop $shop, string $orderSn): array
    {
        return $this->requestShop('GET', $shop, '/api/v2/logistics/get_shipping_parameter', [
            'order_sn' => $orderSn,
        ]);
    }

    public function shipOrder(ShopeeShop $shop, string $orderSn, array $shippingPayload): array
    {
        return $this->requestShop('POST', $shop, '/api/v2/logistics/ship_order', [], array_merge([
            'order_sn' => $orderSn,
        ], $shippingPayload));
    }

    public function getTrackingNumber(ShopeeShop $shop, string $orderSn): ?string
    {
        $res = $this->requestShop('GET', $shop, '/api/v2/logistics/get_tracking_number', [
            'order_sn' => $orderSn,
        ]);

        $tracking = trim((string) ($res['tracking_number'] ?? $res['first_mile_tracking_number'] ?? ''));

        return $tracking !== '' ? $tracking : null;
    }

    public function createShippingDocument(ShopeeShop $shop, array $orderList): array
    {
        return $this->requestShop('POST', $shop, '/api/v2/logistics/create_shipping_document', [], [
            'order_list' => $orderList,
        ]);
    }

    public function getShippingDocumentJobStatus(ShopeeShop $shop, array $orderList): array
    {
        return $this->requestShop('POST', $shop, '/api/v2/logistics/get_shipping_document_result', [], [
            'order_list' => $orderList,
        ]);
    }

    public function downloadShippingDocument(ShopeeShop $shop, array $orderList): string
    {
        $shop = $this->ensureFreshToken($shop);
        $path = '/api/v2/logistics/download_shipping_document';
        $params = $this->buildShopAuthQuery($shop, $path);

        $response = $this->http()
            ->withQueryParameters($params)
            ->post($path, ['order_list' => $orderList]);

        if (! $response->successful()) {
            throw new RuntimeException('Gagal mengunduh PDF resi Shopee: HTTP '.$response->status());
        }

        $pdf = $response->body();
        if (! str_starts_with($pdf, '%PDF-') || ! str_ends_with(rtrim($pdf), '%%EOF')) {
            throw new RuntimeException('Shopee belum mengembalikan dokumen PDF resi yang lengkap.');
        }

        return $pdf;
    }

    private function postPublic(string $path, array $body): array
    {
        $this->assertConfigured();

        $partnerId = (string) config('shopee.partner_id');
        $partnerKey = (string) config('shopee.partner_key');
        $timestamp = time();
        $sign = $this->signature->signPublic($partnerId, $path, $timestamp, $partnerKey);

        $response = $this->http()
            ->withQueryParameters([
                'partner_id' => (int) $partnerId,
                'timestamp' => $timestamp,
                'sign' => $sign,
            ])
            ->post($path, $body);

        return $this->unwrapResponse($response);
    }

    private function requestShop(string $method, ShopeeShop $shop, string $path, array $query = [], array $body = []): array
    {
        $shop = $this->ensureFreshToken($shop);
        $authQuery = $this->buildShopAuthQuery($shop, $path);

        $pending = $this->http()->withQueryParameters(array_merge($authQuery, $query));

        $response = strtoupper($method) === 'POST'
            ? $pending->post($path, $body)
            : $pending->get($path);

        return $this->unwrapResponse($response);
    }

    private function buildShopAuthQuery(ShopeeShop $shop, string $path): array
    {
        $this->assertConfigured();

        $partnerId = (string) config('shopee.partner_id');
        $partnerKey = (string) config('shopee.partner_key');
        $timestamp = time();
        $sign = $this->signature->signShop(
            $partnerId,
            $path,
            $timestamp,
            (string) $shop->access_token,
            (int) $shop->shop_id,
            $partnerKey,
        );

        return [
            'partner_id' => (int) $partnerId,
            'timestamp' => $timestamp,
            'access_token' => (string) $shop->access_token,
            'shop_id' => (int) $shop->shop_id,
            'sign' => $sign,
        ];
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('shopee.api_base_url'), '/'))
            ->acceptJson()
            ->timeout(20);
    }

    private function unwrapResponse(Response $response): array
    {
        $json = $response->json();

        if (! $response->successful()) {
            $msg = is_array($json) ? ($json['message'] ?? $json['error'] ?? $response->body()) : $response->body();
            throw new RuntimeException('Shopee API HTTP '.$response->status().': '.$msg);
        }

        if (is_array($json) && ! empty($json['error'])) {
            throw new RuntimeException('Shopee API ['.$json['error'].']: '.($json['message'] ?? 'Unknown error'));
        }

        return $json['response'] ?? $json ?? [];
    }

    private function assertNoFailureList(array $result, string $actionLabel): array
    {
        $failures = $result['failure_list'] ?? null;
        if (! is_array($failures) || $failures === []) {
            return $result;
        }

        $reasons = collect($failures)
            ->map(function ($item): string {
                if (! is_array($item)) {
                    return (string) $item;
                }

                $reason = trim((string) ($item['failed_reason'] ?? $item['fail_message'] ?? $item['failed_message'] ?? 'Ditolak Shopee'));
                $modelId = $item['model_id'] ?? null;

                return $modelId !== null ? "Model {$modelId}: {$reason}" : $reason;
            })
            ->filter()
            ->implode('; ');

        throw new RuntimeException(
            "Shopee menolak pembaruan {$actionLabel}: ".($reasons !== '' ? $reasons : 'item masuk dalam failure_list Shopee.')
        );
    }

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('SHOPEE_PARTNER_ID dan SHOPEE_PARTNER_KEY belum diisi pada .env backend.');
        }
    }
}
