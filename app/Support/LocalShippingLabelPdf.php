<?php

namespace App\Support;

use App\Models\Order;

class LocalShippingLabelPdf
{
    /**
     * Render a minimal, valid A5 local shipping label PDF when Shopee AWB API is not connected.
     */
    public static function render(Order $order): string
    {
        $order->loadMissing(['items', 'shopeeShop']);

        $shopName = self::sanitizeText($order->shopeeShop?->shop_name ?: 'Shopee Seller');
        $orderSn = self::sanitizeText($order->shopee_order_sn);
        $carrier = self::sanitizeText($order->shipping_carrier ?: 'Belum ditentukan');
        $tracking = self::sanitizeText($order->tracking_number ?: 'BELUM-ATUR-KIRIM');
        $recipient = self::sanitizeText($order->recipient_name ?: $order->buyer_username ?: 'Pembeli Shopee');
        $status = self::sanitizeText($order->order_status);
        $createdAt = $order->order_created_at?->timezone('Asia/Jakarta')->format('d M Y H:i') ?? '-';

        $lines = [
            ['font' => 'F2', 'size' => 14, 'text' => 'RESI PENGIRIMAN SHOPEE (LOKAL)'],
            ['font' => 'F1', 'size' => 9, 'text' => "Toko Pengirim: {$shopName}"],
            ['font' => 'F1', 'size' => 9, 'text' => '------------------------------------------------------------'],
            ['font' => 'F2', 'size' => 11, 'text' => "No. Pesanan : {$orderSn}"],
            ['font' => 'F2', 'size' => 11, 'text' => "No. Resi    : {$tracking}"],
            ['font' => 'F1', 'size' => 10, 'text' => "Ekspedisi   : {$carrier}"],
            ['font' => 'F1', 'size' => 10, 'text' => "Status      : {$status}"],
            ['font' => 'F1', 'size' => 10, 'text' => "Tanggal     : {$createdAt}"],
            ['font' => 'F1', 'size' => 10, 'text' => "Penerima    : {$recipient}"],
            ['font' => 'F1', 'size' => 9, 'text' => '------------------------------------------------------------'],
            ['font' => 'F2', 'size' => 10, 'text' => 'Daftar Produk:'],
        ];

        $itemLinesCount = 0;
        foreach ($order->items as $idx => $item) {
            if ($itemLinesCount >= 16) {
                $lines[] = ['font' => 'F1', 'size' => 9, 'text' => '... (dan item lainnya)'];
                break;
            }
            $sku = $item->sku_snapshot ? "[{$item->sku_snapshot}] " : '';
            $variant = $item->variant_name_snapshot ? " ({$item->variant_name_snapshot})" : '';
            $rawLine = ($idx + 1).". {$sku}{$item->item_name_snapshot}{$variant} x{$item->quantity}";
            foreach (self::wrapText(self::sanitizeText($rawLine), 62) as $wrapped) {
                $lines[] = ['font' => 'F1', 'size' => 9, 'text' => $wrapped];
                $itemLinesCount++;
            }
        }

        $totalRp = number_format((float) $order->total_amount, 0, ',', '.');
        $lines[] = ['font' => 'F1', 'size' => 9, 'text' => '------------------------------------------------------------'];
        $lines[] = ['font' => 'F2', 'size' => 10, 'text' => "Total Pesanan: Rp {$totalRp}"];
        $lines[] = ['font' => 'F1', 'size' => 8, 'text' => 'Catatan: Label sementara lokal. Hubungkan Shopee API untuk AWB resmi.'];

        return self::buildPdfDocument($lines);
    }

    /**
     * @param  array<int, array{font: string, size: int, text: string}>  $lines
     */
    private static function buildPdfDocument(array $lines): string
    {
        $commands = ["0.08 0.08 0.08 rg"];
        $y = 555;

        foreach ($lines as $entry) {
            if ($y < 36) {
                break;
            }
            $escaped = self::escapePdfString($entry['text']);
            $commands[] = "BT /{$entry['font']} {$entry['size']} Tf 28 {$y} Td ({$escaped}) Tj ET";
            $y -= ($entry['size'] >= 13 ? 20 : 16);
        }

        // Draw outer shipping label border on A5 canvas (420 x 595 pt)
        $commands[] = '0.7 w 18 18 384 559 re S';
        $stream = implode("\n", $commands)."\n";

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 420 595] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            5 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>',
            6 => "<< /Length ".strlen($stream)." >>\nstream\n{$stream}endstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0 => 0];

        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xrefOffset = strlen($pdf);
        $count = count($objects) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";

        foreach ($objects as $id => $_) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
        }

        $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";

        return $pdf;
    }

    private static function sanitizeText(string $text): string
    {
        $ascii = preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? '';

        return trim((string) preg_replace('/\s+/', ' ', $ascii));
    }

    /**
     * @return array<int, string>
     */
    private static function wrapText(string $text, int $width): array
    {
        if (strlen($text) <= $width) {
            return [$text];
        }

        return explode("\n", wordwrap($text, $width, "\n", true));
    }

    private static function escapePdfString(string $text): string
    {
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
