<?php

namespace Tests\Feature;

use App\Models\ShopeeShop;
use App\Models\User;
use App\Notifications\OwnerResetPasswordNotification;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class OwnerAuthSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_setup_is_closed_on_a_new_production_installation(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        $this->getJson('/api/setup/status')->assertJsonPath('needs_setup', false);
        $this->postJson('/api/setup/owner', [])->assertForbidden();
        $this->assertDatabaseCount('users', 0);
    }

    public function test_first_time_owner_setup_creates_single_owner_and_locks_permanently(): void
    {
        $this->getJson('/api/setup/status')
            ->assertOk()
            ->assertJsonPath('needs_setup', true);

        // Numeric-only weak password rejected
        $this->postJson('/api/setup/owner', [
            'name' => 'Siti Owner',
            'email' => 'siti@tokosegar.id',
            'password' => '12345678',
            'password_confirmation' => '12345678',
        ])->assertStatus(422);

        // Valid strong owner account succeeds and initializes shop placeholder cleanly
        $this->postJson('/api/setup/owner', [
            'name' => 'Siti Owner',
            'email' => 'siti@tokosegar.id',
            'password' => 'TokoSegar2026!',
            'password_confirmation' => 'TokoSegar2026!',
        ])
            ->assertStatus(201)
            ->assertJsonPath('user.email', 'siti@tokosegar.id')
            ->assertJsonPath('is_shopee_connected', false)
            ->assertJsonPath('shop_name', 'Shopee Seller');

        $this->assertSame(1, User::query()->count());
        $this->assertSame(1, ShopeeShop::query()->count());

        $this->getJson('/api/setup/status')
            ->assertOk()
            ->assertJsonPath('needs_setup', false);

        // Setup endpoint permanently locks once owner exists
        $this->postJson('/api/setup/owner', [
            'name' => 'Penyusup',
            'email' => 'hacker@evil.test',
            'password' => 'Hacker2026!',
            'password_confirmation' => 'Hacker2026!',
        ])->assertStatus(403);

        // Dashboard already works cleanly without 422
        $this->getJson('/api/dashboard')->assertOk();

        // Re-running DatabaseSeeder does not overwrite customized owner credentials
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(1, User::query()->count());
        $this->assertSame('siti@tokosegar.id', User::query()->firstOrFail()->email);
    }

    public function test_login_rate_limits_after_five_failed_attempts_and_resets_on_success(): void
    {
        User::query()->create([
            'name' => 'Admin Toko',
            'email' => 'owner@toko.id',
            'password' => Hash::make('RahasiaToko88!'),
            'email_verified_at' => now(),
        ]);

        RateLimiter::clear('owner@toko.id|127.0.0.1');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'owner@toko.id',
                'password' => 'salah-terus',
            ])->assertStatus(422);
        }

        // 6th attempt blocked with 429
        $this->postJson('/api/login', [
            'email' => 'owner@toko.id',
            'password' => 'RahasiaToko88!',
        ])->assertStatus(429);

        // Once lock expires / cleared, successful login resets attempt counter cleanly
        RateLimiter::clear('owner@toko.id|127.0.0.1');

        $this->postJson('/api/login', [
            'email' => 'owner@toko.id',
            'password' => 'RahasiaToko88!',
        ])->assertOk()->assertJsonPath('user.email', 'owner@toko.id');
    }

    public function test_owner_can_update_credentials_in_settings_with_current_password_and_strength_check(): void
    {
        $user = User::query()->create([
            'name' => 'Owner Awal',
            'email' => 'awal@toko.id',
            'password' => Hash::make('SandiAwal88!'),
            'email_verified_at' => now(),
        ]);

        // Wrong current password rejected
        $this->actingAs($user)
            ->patchJson('/api/user/credentials', [
                'current_password' => 'SalahSandi99!',
                'name' => 'Owner Baru',
                'email' => 'baru@toko.id',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        // Weak new password rejected
        $this->actingAs($user)
            ->patchJson('/api/user/credentials', [
                'current_password' => 'SandiAwal88!',
                'name' => 'Owner Baru',
                'email' => 'baru@toko.id',
                'new_password' => 'lemah',
                'new_password_confirmation' => 'lemah',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_password']);

        // Valid credential update succeeds
        $this->actingAs($user)
            ->patchJson('/api/user/credentials', [
                'current_password' => 'SandiAwal88!',
                'name' => 'Owner Baru',
                'email' => 'baru@toko.id',
                'new_password' => 'SandiKuat2026#',
                'new_password_confirmation' => 'SandiKuat2026#',
            ])
            ->assertOk()
            ->assertJsonPath('user.name', 'Owner Baru')
            ->assertJsonPath('user.email', 'baru@toko.id');

        $this->postJson('/api/logout')->assertOk();

        // Old password fails, new email + password works
        $this->postJson('/api/login', [
            'email' => 'baru@toko.id',
            'password' => 'SandiAwal88!',
        ])->assertStatus(422);

        $this->postJson('/api/login', [
            'email' => 'baru@toko.id',
            'password' => 'SandiKuat2026#',
        ])->assertOk()->assertJsonPath('user.email', 'baru@toko.id');
    }

    public function test_forgot_and_reset_password_via_notification_token_and_artisan_reset_command(): void
    {
        Notification::fake();

        $user = User::query()->create([
            'name' => 'Owner Seller',
            'email' => 'seller@toko.id',
            'password' => Hash::make('SandiLama99!'),
            'email_verified_at' => now(),
        ]);

        // Non-existent email still returns generic 200 without sending email
        $this->postJson('/api/forgot-password', ['email' => 'tidakada@toko.id'])->assertOk();
        Notification::assertNothingSent();

        // Registered email sends custom frontend reset URL notification
        $this->postJson('/api/forgot-password', ['email' => 'seller@toko.id'])->assertOk();

        $capturedToken = '';
        Notification::assertSentTo($user, OwnerResetPasswordNotification::class, function (OwnerResetPasswordNotification $notification) use (&$capturedToken, $user): bool {
            $capturedToken = $notification->token;
            $mail = $notification->toMail($user);

            return str_contains((string) $mail->actionUrl, '/reset-password?')
                && str_contains((string) $mail->actionUrl, 'token='.$notification->token);
        });

        $this->assertNotSame('', $capturedToken);

        // Invalid token rejected
        $this->postJson('/api/reset-password', [
            'token' => 'token-palsu',
            'email' => 'seller@toko.id',
            'password' => 'SandiBaru88!',
            'password_confirmation' => 'SandiBaru88!',
        ])->assertStatus(422);

        // Valid token resets password cleanly
        $this->postJson('/api/reset-password', [
            'token' => $capturedToken,
            'email' => 'seller@toko.id',
            'password' => 'SandiBaru88!',
            'password_confirmation' => 'SandiBaru88!',
        ])->assertOk();

        $this->assertTrue(Hash::check('SandiBaru88!', $user->fresh()->password));

        // Artisan emergency reset command also works non-interactively
        $this->artisan('app:reset-admin', [
            'email' => 'darurat@toko.id',
            '--password' => 'DaruratKuat77!',
            '--name' => 'Owner Darurat',
        ])->assertExitCode(0);

        $fresh = User::query()->firstOrFail();
        $this->assertSame('darurat@toko.id', $fresh->email);
        $this->assertSame('Owner Darurat', $fresh->name);
        $this->assertTrue(Hash::check('DaruratKuat77!', $fresh->password));
    }
}
