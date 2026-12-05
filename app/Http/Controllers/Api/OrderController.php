<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\Shopee\ActiveShopResolver;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeSyncService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class OrderController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
        private readonly ShopeeClient $shopeeClient,
        private readonly ShopeeSyncService $syncService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $shop = $this->shopResolver->resolve();
        $status = trim((string) $request->query('order_status', ''));
        $fulfillment = trim((string) $request->query('internal_fulfillment_status', ''));
        $search = mb_strtolower(trim((string) $request->query('search', '')));

        $orders = Order::query()
            ->with(['items', 'financial'])
            ->where('shopee_shop_id', $shop->id)
            ->when($status !== '' && $status !== 'ALL', fn ($q) => $q->where('order_status', $status))
            ->when($fulfillment !== '' && $fulfillment !== 'ALL', fn ($q) => $q->where('internal_fulfillment_status', $fulfillment))
            ->when($search !== '', function ($q) use ($search): void {
                $pattern = "%{$search}%";
                $q->where(function ($inner) use ($pattern): void {
                    $inner->whereRaw('LOWER(shopee_order_sn) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(COALESCE(buyer_username, \'\')) LIKE ?', [$pattern])
                        ->orWhereRaw('LOWER(COALESCE(tracking_number, \'\')) LIKE ?', [$pattern]);
                });
            })
            ->orderByDesc('order_created_at')
            ->paginate(20);

        $counts = Order::query()
            ->where('shopee_shop_id', $shop->id)
            ->selectRaw('order_status, COUNT(*) as total')
            ->groupBy('order_status')
            ->pluck('total', 'order_status');

        return response()->json([
            'orders' => $orders,
            'status_counts' => $counts,
        ]);
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json([
            'order' => $order->load(['items', 'financial']),
        ]);
    }

    public function updateInternalStatus(Request $request, Order $order): JsonResponse
    {
        $validated = $request->validate([
            'internal_fulfillment_status' => ['required', 'in:UNPROCESSED,LABEL_PRINTED,PACKED,HANDED_OVER,CANCELLED'],
        ]);

        $order->update([
            'internal_fulfillment_status' => $validated['internal_fulfillment_status'],
        ]);

        return response()->json([
            'message' => 'Status internal gudang diperbarui.',
            'order' => $order->fresh(['items', 'financial']),
        ]);
    }

    public function ship(Request $request, Order $order): JsonResponse
    {
        $order->load('shopeeShop');
        $shop = $order->shopeeShop;

        if ($shop->status === 'connected') {
            $paramRes = $this->shopeeClient->getShippingParameter($shop, $order->shopee_order_sn);
            $pickupList = $paramRes['pickup']['address_list'] ?? [];
            $payload = [];

            if (! empty($pickupList)) {
                $addressId = $pickupList[0]['address_id'];
                $timeSlotId = $pickupList[0]['time_slot_list'][0]['pickup_time_id'] ?? null;
                $payload['pickup'] = array_filter([
                    'address_id' => $addressId,
                    'pickup_time_id' => $timeSlotId,
                ]);
            } else {
                $payload['dropoff'] = $request->input('dropoff', (object) []);
            }

            $this->shopeeClient->shipOrder($shop, $order->shopee_order_sn, $payload);
            $order->update([
                'order_status' => 'PROCESSED',
                'internal_fulfillment_status' => 'PACKED',
            ]);

            return response()->json([
                'message' => 'Pengiriman berhasil diatur ke Shopee.',
                'order' => $order->fresh(['items', 'financial']),
            ]);
        }

        // Demo mode simulation
        $order->update([
            'order_status' => 'PROCESSED',
            'internal_fulfillment_status' => 'PACKED',
            'tracking_number' => $order->tracking_number ?: 'SPXDEMO'.now()->format('His'),
        ]);

        return response()->json([
            'message' => 'Simulasi atur pengiriman berhasil (mode demo). Hubungkan akun Shopee untuk memanggil Logistics API asli.',
            'order' => $order->fresh(['items', 'financial']),
        ]);
    }

    public function shippingLabel(Order $order): Response
    {
        $order->load('shopeeShop');
        $shop = $order->shopeeShop;

        if ($shop->status !== 'connected') {
            return response()->json([
                'message' => 'Download resi PDF asli membutuhkan koneksi Shopee aktif (mode demo saat ini tidak memiliki file AWB dari Shopee).',
            ], 422);
        }

        $orderList = [['order_sn' => $order->shopee_order_sn]];
        $this->shopeeClient->createShippingDocument($shop, $orderList);
        $pdfBytes = $this->shopeeClient->downloadShippingDocument($shop, $orderList);

        $order->update(['internal_fulfillment_status' => 'LABEL_PRINTED']);

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="resi-'.$order->shopee_order_sn.'.pdf"',
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $days = max(1, min(90, (int) $request->input('days', 15)));
        $shop = $this->shopResolver->resolve();
        $count = $this->syncService->syncOrders($shop, Carbon::now('Asia/Jakarta')->subDays($days), Carbon::now('Asia/Jakarta'));

        return response()->json([
            'message' => "Sinkronisasi {$count} pesanan dari Shopee berhasil.",
            'synced_count' => $count,
        ]);
    }
}
