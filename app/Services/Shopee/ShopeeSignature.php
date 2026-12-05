<?php

namespace App\Services\Shopee;

class ShopeeSignature
{
    public function signPublic(string $partnerId, string $path, int $timestamp, string $partnerKey): string
    {
        $baseString = $partnerId.$path.$timestamp;

        return hash_hmac('sha256', $baseString, $partnerKey);
    }

    public function signShop(
        string $partnerId,
        string $path,
        int $timestamp,
        string $accessToken,
        int|string $shopId,
        string $partnerKey,
    ): string {
        $baseString = $partnerId.$path.$timestamp.$accessToken.$shopId;

        return hash_hmac('sha256', $baseString, $partnerKey);
    }

    public function verifyWebhook(
        string $callbackUrl,
        string $rawBody,
        string $partnerKey,
        string $receivedSignature,
    ): bool {
        if ($partnerKey === '' || $receivedSignature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $callbackUrl.'|'.$rawBody, $partnerKey);

        return hash_equals($expected, strtolower(trim($receivedSignature)));
    }
}
