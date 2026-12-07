<?php

namespace App\Jobs;

use App\Models\ShopeeShop;
use App\Models\WebhookEvent;
use App\Services\Analytics\FeeDriftDetectorService;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class ProcessShopeeWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $webhookEventId,
    ) {}

    public function handle(
        ShopeeClient $client,
        ShopeeSyncService $syncService,
        FeeDriftDetectorService $driftDetector,
    ): void {
        $event = WebhookEvent::query()->find($this->webhookEventId);
        if (! $event) {
            return;
        }

        try {
            $payload = $event->payload;
            $shopId = (int) ($payload['shop_id'] ?? $event->shopee_shop_id ?? 0);
            $shop = ShopeeShop::query()->where('shop_id', $shopId)->first();

            // Code 3 = order_status_push, Code 4 = order_trackingno_push
            if ($shop && in_array((int) $event->event_code, [3, 4], true) && ! empty($payload['data']['order_sn'])) {
                $orderSn = (string) $payload['data']['order_sn'];
                $detailRes = $client->getOrderDetail($shop, [$orderSn]);

                foreach ($detailRes['order_list'] ?? [] as $orderData) {
                    $order = $syncService->upsertOrderFromDetail($shop, $orderData);
                    if ($order->order_status === 'COMPLETED') {
                        $syncService->syncEscrowForOrder($shop, $order);
                        $driftDetector->evaluate($shop);
                    }
                }
            } elseif ($shop && (int) $event->event_code === 2) {
                // Code 2 = shop_authorization_canceled_push
                $shop->update(['status' => 'disconnected']);
            }

            $event->update([
                'status' => 'processed',
                'processed_at' => now(),
            ]);
        } catch (Throwable $e) {
            $event->update([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'processed_at' => now(),
            ]);

            throw $e;
        }
    }
}
