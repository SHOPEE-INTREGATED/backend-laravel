<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessShopeeWebhookJob;
use App\Models\WebhookEvent;
use App\Services\Shopee\ShopeeSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShopeeWebhookController extends Controller
{
    public function __construct(
        private readonly ShopeeSignature $signature,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $rawBody = $request->getContent();
        $receivedSignature = (string) $request->header('Authorization', '');
        $partnerKey = (string) config('shopee.partner_key', '');
        $callbackUrl = (string) (config('shopee.webhook_url') ?: $request->fullUrl());

        if ($partnerKey === '' || ! $this->signature->verifyWebhook($callbackUrl, $rawBody, $partnerKey, $receivedSignature)) {
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded)) {
            return response()->json(['message' => 'Invalid JSON payload'], 400);
        }

        $eventCode = (int) ($decoded['code'] ?? 0);
        $eventName = match ($eventCode) {
            3 => 'order_status_push',
            4 => 'order_trackingno_push',
            1 => 'shop_authorization_push',
            2 => 'shop_authorization_canceled_push',
            default => 'shopee_push_'.$eventCode,
        };

        $event = WebhookEvent::query()->create([
            'shopee_shop_id' => isset($decoded['shop_id']) ? (int) $decoded['shop_id'] : null,
            'event_code' => $eventCode,
            'event_name' => $eventName,
            'order_sn' => $decoded['data']['order_sn'] ?? null,
            'payload' => $decoded,
            'signature' => $receivedSignature,
            'status' => 'pending',
            'received_at' => now(),
        ]);

        ProcessShopeeWebhookJob::dispatch($event->id);

        return response()->json(['status' => 'ok'], 200);
    }
}
