<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\ShopeeShop;
use App\Services\Shopee\ActiveShopResolver;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeSyncService;
use App\Support\LocalShippingLabelPdf;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

        $query = Order::query()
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
            ->orderByDesc('id');

        $perPage = 20;
        $totalOrders = (clone $query)->count();
        $lastPage = max(1, (int) ceil($totalOrders / $perPage));
        $safePage = min(max(1, (int) $request->query('page', 1)), $lastPage);

        $orders = $query->paginate($perPage, ['*'], 'page', $safePage);

        $counts = Order::query()
            ->where('shopee_shop_id', $shop->id)
            ->selectRaw('order_status, COUNT(*) as total')
            ->groupBy('order_status')
            ->pluck('total', 'order_status');

        $statusCounts = [
            'ALL' => (int) $counts->sum(),
            'READY_TO_SHIP' => (int) ($counts['READY_TO_SHIP'] ?? 0),
            'PROCESSED' => (int) ($counts['PROCESSED'] ?? 0),
            'SHIPPED' => (int) ($counts['SHIPPED'] ?? 0),
            'COMPLETED' => (int) ($counts['COMPLETED'] ?? 0),
            'CANCELLED' => (int) ($counts['CANCELLED'] ?? 0),
        ];

        return response()->json([
            'orders' => $orders,
            'status_counts' => $statusCounts,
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
            $trackingNumber = $this->runShopeeOperation(function () use ($request, $order, $shop): ?string {
                $paramRes = $this->shopeeClient->getShippingParameter($shop, $order->shopee_order_sn);
                $payload = $this->buildShopeeShipPayload($request, $shop, $paramRes);
                $this->shopeeClient->shipOrder($shop, $order->shopee_order_sn, $payload);

                return $this->fetchLiveTrackingNumber($shop, $order);
            });

            $order->update([
                'order_status' => 'PROCESSED',
                'internal_fulfillment_status' => in_array($order->internal_fulfillment_status, ['UNPROCESSED', 'LABEL_PRINTED'], true)
                    ? 'PACKED'
                    : $order->internal_fulfillment_status,
                'tracking_number' => $trackingNumber ?: $order->tracking_number,
            ]);

            return response()->json([
                'message' => $trackingNumber
                    ? "Pengiriman berhasil diatur ke Shopee (Resi: {$trackingNumber})."
                    : 'Pengiriman berhasil diatur ke Shopee.',
                'order' => $order->fresh(['items', 'financial']),
            ]);
        }

        abort_unless($shop->status === 'demo', 422, 'Hubungkan kembali toko Shopee untuk memproses pengiriman.');
        $order->update([
            'order_status' => 'PROCESSED',
            'internal_fulfillment_status' => 'PACKED',
            'tracking_number' => $order->tracking_number ?: 'SPXLOKAL'.now()->format('His'),
        ]);

        return response()->json([
            'message' => 'Pengiriman diperbarui secara lokal. Hubungkan toko Shopee untuk mengirim via Logistics API resmi.',
            'order' => $order->fresh(['items', 'financial']),
        ]);
    }

    public function shippingLabel(Order $order): Response
    {
        if ($order->order_status === 'CANCELLED') {
            return response()->json([
                'message' => 'Pesanan yang dibatalkan tidak memiliki resi pengiriman.',
            ], 422);
        }

        $order->load(['shopeeShop', 'items']);
        $shop = $order->shopeeShop;

        if ($shop->status !== 'connected') {
            abort_unless($shop->status === 'demo', 422, 'Hubungkan kembali toko Shopee untuk mencetak resi resmi.');
            $pdfBytes = LocalShippingLabelPdf::render($order);
            if ($order->internal_fulfillment_status === 'UNPROCESSED') {
                $order->update(['internal_fulfillment_status' => 'LABEL_PRINTED']);
            }

            return response($pdfBytes, 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="resi-lokal-'.$order->shopee_order_sn.'.pdf"',
            ]);
        }

        $orderList = [['order_sn' => $order->shopee_order_sn]];
        $pdfBytes = $this->runShopeeOperation(function () use ($shop, $orderList): string {
            $this->shopeeClient->createShippingDocument($shop, $orderList);
            $this->waitForShippingDocumentReady($shop, $orderList);

            return $this->shopeeClient->downloadShippingDocument($shop, $orderList);
        });

        if ($order->internal_fulfillment_status === 'UNPROCESSED') {
            $order->update(['internal_fulfillment_status' => 'LABEL_PRINTED']);
        }

        return response($pdfBytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="resi-'.$order->shopee_order_sn.'.pdf"',
        ]);
    }

    public function sync(Request $request): JsonResponse
    {
        $days = max(1, min(90, (int) $request->input('days', 15)));
        $shop = $this->shopResolver->resolve();

        $count = $this->runShopeeOperation(fn (): int => $this->syncService->syncOrders(
            $shop,
            Carbon::now('Asia/Jakarta')->subDays($days),
            Carbon::now('Asia/Jakarta'),
        ));

        return response()->json([
            'message' => "Sinkronisasi {$count} pesanan dari Shopee berhasil.",
            'synced_count' => $count,
        ]);
    }

    /**
     * Execute a Shopee API operation cleanly, surfacing RuntimeException failures as HTTP 422 JSON.
     *
     * @template T
     *
     * @param  callable(): T  $operation
     * @return T
     */
    private function runShopeeOperation(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage(), $e);
        }
    }

    /**
     * Poll Shopee shipping document readiness briefly before calling downloadShippingDocument.
     *
     * @param  array<int, array<string, mixed>>  $orderList
     */
    private function waitForShippingDocumentReady(ShopeeShop $shop, array $orderList): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $statusRes = $this->shopeeClient->getShippingDocumentJobStatus($shop, $orderList);
            $docStatus = strtoupper((string) ($statusRes['result_list'][0]['status'] ?? ''));

            if ($docStatus === 'FAILED') {
                throw new RuntimeException('Shopee gagal membuat dokumen resi PDF untuk pesanan ini.');
            }

            if ($docStatus === 'READY') {
                return;
            }

            if ($attempt < 2) {
                usleep(300000);
            }
        }

        throw new RuntimeException('Dokumen resi Shopee belum siap. Coba cetak kembali sebentar lagi.');
    }

    /**
     * Build a Shopee ship_order payload from explicit overrides or get_shipping_parameter info_needed.
     *
     * @param  array<string, mixed>  $paramRes
     * @return array<string, mixed>
     */
    private function buildShopeeShipPayload(Request $request, ShopeeShop $shop, array $paramRes): array
    {
        foreach (['pickup', 'dropoff', 'non_integrated'] as $explicitMode) {
            $explicit = $request->input($explicitMode);
            if (is_array($explicit) && $explicit !== []) {
                return [$explicitMode => $explicit];
            }
        }

        $infoNeeded = is_array($paramRes['info_needed'] ?? null) ? $paramRes['info_needed'] : [];
        $pickupList = $paramRes['pickup']['address_list'] ?? [];

        if (! empty($pickupList)) {
            return ['pickup' => $this->resolvePickupPayload($pickupList, $infoNeeded['pickup'] ?? null)];
        }

        if (array_key_exists('dropoff', $infoNeeded) || isset($paramRes['dropoff'])) {
            return ['dropoff' => $this->resolveDropoffPayload($request, $shop, $paramRes['dropoff'] ?? [], $infoNeeded['dropoff'] ?? null)];
        }

        if (array_key_exists('non_integrated', $infoNeeded)) {
            $trackingNo = trim((string) $request->input('tracking_no', ''));
            if ($trackingNo === '') {
                throw new RuntimeException('Pesanan ini memakai kurir non-integrated yang memerlukan nomor resi manual.');
            }

            return ['non_integrated' => ['tracking_no' => $trackingNo]];
        }

        return ['dropoff' => (object) []];
    }

    /**
     * @param  array<int, array<string, mixed>>  $pickupList
     * @return array<string, mixed>|object
     */
    private function resolvePickupPayload(array $pickupList, mixed $neededFields): array|object
    {
        $selectedAddress = collect($pickupList)->first(function ($addr): bool {
            $flags = is_array($addr['address_flag'] ?? null) ? $addr['address_flag'] : [];

            return in_array('pickup_address', $flags, true) || in_array('default_address', $flags, true);
        }) ?? $pickupList[0];

        $needed = is_array($neededFields) ? $neededFields : ['address_id', 'pickup_time_id'];
        $payload = [];

        if ((empty($needed) || in_array('address_id', $needed, true)) && isset($selectedAddress['address_id'])) {
            $payload['address_id'] = $selectedAddress['address_id'];
        }

        $firstSlotId = $selectedAddress['time_slot_list'][0]['pickup_time_id'] ?? null;
        if ((empty($needed) || in_array('pickup_time_id', $needed, true)) && $firstSlotId !== null) {
            $payload['pickup_time_id'] = $firstSlotId;
        }

        return $payload !== [] ? $payload : (object) [];
    }

    /**
     * @param  array<string, mixed>  $dropoffData
     * @return array<string, mixed>|object
     */
    private function resolveDropoffPayload(Request $request, ShopeeShop $shop, array $dropoffData, mixed $neededFields): array|object
    {
        $needed = is_array($neededFields) ? $neededFields : [];
        $branches = is_array($dropoffData['branch_list'] ?? null) ? $dropoffData['branch_list'] : [];
        $slugs = is_array($dropoffData['slug_list'] ?? null) ? $dropoffData['slug_list'] : [];
        $payload = [];

        if (in_array('branch_id', $needed, true) || ! empty($branches)) {
            $branchId = $request->input('branch_id') ?? ($branches[0]['branch_id'] ?? null);
            if (in_array('branch_id', $needed, true) && $branchId === null) {
                throw new RuntimeException('Kurir dropoff membutuhkan branch_id agen kurir Shopee, namun daftar branch kosong.');
            }
            if ($branchId !== null) {
                $payload['branch_id'] = $branchId;
            }
        }

        if (in_array('slug', $needed, true)) {
            $slug = $request->input('slug') ?? ($slugs[0]['slug'] ?? null);
            if ($slug !== null) {
                $payload['slug'] = $slug;
            }
        }

        if (in_array('sender_real_name', $needed, true)) {
            $payload['sender_real_name'] = trim((string) ($request->input('sender_real_name') ?: $shop->shop_name ?: 'Seller'));
        }

        if (in_array('tracking_no', $needed, true)) {
            $trackingNo = trim((string) $request->input('tracking_no', ''));
            if ($trackingNo === '') {
                throw new RuntimeException('Kurir dropoff ini membutuhkan nomor resi manual (tracking_no).');
            }
            $payload['tracking_no'] = $trackingNo;
        }

        return $payload !== [] ? $payload : (object) [];
    }

    private function fetchLiveTrackingNumber(ShopeeShop $shop, Order $order): ?string
    {
        try {
            $tracking = $this->shopeeClient->getTrackingNumber($shop, $order->shopee_order_sn);
            if ($tracking !== null) {
                return $tracking;
            }
        } catch (RuntimeException) {
            // Fall back to getOrderDetail or existing tracking number cleanly
        }

        try {
            $detail = $this->shopeeClient->getOrderDetail($shop, [$order->shopee_order_sn]);
            $tracking = trim((string) ($detail['order_list'][0]['tracking_no'] ?? ''));
            if ($tracking !== '') {
                return $tracking;
            }
        } catch (RuntimeException) {
            // Keep ship_order success even if carrier tracking allocation is slightly delayed
        }

        return $order->tracking_number;
    }
}
