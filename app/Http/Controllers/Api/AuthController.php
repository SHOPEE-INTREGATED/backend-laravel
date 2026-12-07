<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Shopee\ActiveShopResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            return response()->json([
                'message' => 'Email atau kata sandi tidak cocok.',
                'errors' => [
                    'email' => ['Email atau kata sandi tidak cocok.'],
                ],
            ], 422);
        }

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $shop = $this->shopResolver->resolveOptional();

        return response()->json([
            'user' => Auth::guard('web')->user(),
            'brand_logo' => $shop?->brand_logo,
            'shop_name' => $shop?->shop_name,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Berhasil keluar.']);
    }

    public function me(Request $request): JsonResponse
    {
        $shop = $this->shopResolver->resolveOptional();

        return response()->json([
            'user' => $request->user(),
            'brand_logo' => $shop?->brand_logo,
            'shop_name' => $shop?->shop_name,
        ]);
    }
}
