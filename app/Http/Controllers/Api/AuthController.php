<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ShopeeShop;
use App\Models\User;
use App\Services\Shopee\ActiveShopResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AuthController extends Controller
{
    private const MAX_LOGIN_ATTEMPTS = 5;

    private const LOGIN_DECAY_SECONDS = 60;

    public function __construct(
        private readonly ActiveShopResolver $shopResolver,
    ) {}

    public function setupStatus(): JsonResponse
    {
        return response()->json([
            'needs_setup' => app()->environment('local', 'testing') && ! User::query()->exists(),
        ]);
    }

    public function setupOwner(Request $request): JsonResponse
    {
        abort_unless(app()->environment('local', 'testing'), 403, 'Aktivasi pemilik dilakukan melalui konsol server.');

        if (User::query()->exists()) {
            throw new HttpException(403, 'Akun pemilik sudah aktif. Pendaftaran awal dikunci.');
        }

        $validated = $request->validate(
            [
                'name' => ['required', 'string', 'max:100'],
                'email' => ['required', 'email:rfc', 'max:255', 'unique:users,email'],
                'password' => ['required', 'confirmed', ...$this->strongPasswordRules()],
            ],
            $this->passwordMessages(),
        );

        $user = DB::transaction(function () use ($validated): User {
            if (User::query()->lockForUpdate()->exists()) {
                throw new HttpException(403, 'Akun pemilik sudah aktif. Pendaftaran awal dikunci.');
            }

            $created = User::query()->create([
                'name' => trim((string) $validated['name']),
                'email' => trim((string) $validated['email']),
                'password' => (string) $validated['password'],
                'email_verified_at' => now(),
            ]);

            if (ShopeeShop::query()->doesntExist()) {
                ShopeeShop::query()->create([
                    'shop_id' => 0,
                    'shop_name' => 'Shopee Seller',
                    'region' => 'ID',
                    'status' => 'disconnected',
                    'is_sandbox' => (bool) config('shopee.is_sandbox'),
                ]);
            }

            return $created;
        });

        Auth::guard('web')->login($user, true);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json([
            'message' => 'Akun pemilik berhasil dibuat.',
            'user' => $user,
            ...$this->shopResolver->brandPayload(),
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $throttleKey = $this->loginThrottleKey((string) $credentials['email'], (string) $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, self::MAX_LOGIN_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'message' => "Terlalu banyak percobaan masuk gagal. Silakan coba lagi dalam {$seconds} detik.",
            ], 429);
        }

        if (! Auth::guard('web')->attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($throttleKey, self::LOGIN_DECAY_SECONDS);

            return response()->json([
                'message' => 'Email atau kata sandi tidak cocok.',
                'errors' => [
                    'email' => ['Email atau kata sandi tidak cocok.'],
                ],
            ], 422);
        }

        RateLimiter::clear($throttleKey);

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        return response()->json([
            'user' => Auth::guard('web')->user(),
            ...$this->shopResolver->brandPayload(),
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
        return response()->json([
            'user' => $request->user(),
            ...$this->shopResolver->brandPayload(),
        ]);
    }

    public function updateCredentials(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate(
            [
                'current_password' => ['required', 'string', 'current_password:web'],
                'name' => ['required', 'string', 'max:100'],
                'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
                'new_password' => ['nullable', 'confirmed', ...$this->strongPasswordRules()],
            ],
            [
                'current_password.required' => 'Kata sandi saat ini wajib diisi untuk konfirmasi keamanan.',
                'current_password.current_password' => 'Kata sandi saat ini tidak sesuai.',
                'email.unique' => 'Email tersebut sudah digunakan.',
                ...$this->passwordMessages('new_password'),
            ],
        );

        $user->name = trim((string) $validated['name']);
        $user->email = trim((string) $validated['email']);
        if (! empty($validated['new_password'])) {
            $user->password = (string) $validated['new_password'];
        }
        $user->save();

        return response()->json([
            'message' => 'Email dan keamanan akun berhasil diperbarui.',
            'user' => $user->fresh(),
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email:rfc'],
        ]);

        PasswordBroker::sendResetLink(['email' => trim((string) $validated['email'])]);

        return response()->json([
            'message' => 'Jika email terdaftar, tautan reset kata sandi telah dikirim ke email Anda.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate(
            [
                'token' => ['required', 'string'],
                'email' => ['required', 'email:rfc'],
                'password' => ['required', 'confirmed', ...$this->strongPasswordRules()],
            ],
            $this->passwordMessages(),
        );

        $status = PasswordBroker::reset(
            [
                'token' => $validated['token'],
                'email' => trim((string) $validated['email']),
                'password' => $validated['password'],
                'password_confirmation' => $request->input('password_confirmation'),
            ],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ])->save();
            },
        );

        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => ['Tautan reset kata sandi tidak valid atau sudah kedaluwarsa.'],
            ]);
        }

        RateLimiter::clear($this->loginThrottleKey((string) $validated['email'], (string) $request->ip()));

        return response()->json([
            'message' => 'Kata sandi berhasil diperbarui. Silakan masuk dengan kata sandi baru Anda.',
        ]);
    }

    private function loginThrottleKey(string $email, string $ip): string
    {
        return Str::transliterate(Str::lower(trim($email)).'|'.$ip);
    }

    /**
     * @return list<mixed>
     */
    private function strongPasswordRules(): array
    {
        return ['string', PasswordRule::min(8)->letters()->numbers()];
    }

    /**
     * @return array<string, string>
     */
    private function passwordMessages(string $field = 'password'): array
    {
        return [
            "{$field}.required" => 'Kata sandi wajib diisi.',
            "{$field}.confirmed" => 'Konfirmasi kata sandi tidak cocok.',
            "{$field}.min" => 'Kata sandi minimal 8 karakter.',
            "{$field}.letters" => 'Kata sandi harus mengandung huruf.',
            "{$field}.numbers" => 'Kata sandi harus mengandung angka.',
        ];
    }
}
