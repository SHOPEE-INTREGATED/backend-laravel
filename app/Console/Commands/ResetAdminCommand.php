<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class ResetAdminCommand extends Command
{
    protected $signature = 'app:reset-admin
        {email? : Email login baru atau yang sudah terdaftar}
        {--password= : Kata sandi baru (min. 8 karakter, kombinasi huruf & angka)}
        {--name= : Nama pemilik akun (opsional)}';

    protected $description = 'Buat atau setel ulang kredensial akun pemilik aplikasi saat dukungan server/darurat';

    public function handle(): int
    {
        $user = User::query()->orderBy('id')->first();

        $emailInput = $this->argument('email');
        if (! is_string($emailInput) || trim($emailInput) === '') {
            if ($user) {
                $emailInput = $this->input->isInteractive()
                    ? (string) $this->ask('Email login pemilik', $user->email)
                    : $user->email;
            } elseif ($this->input->isInteractive()) {
                $emailInput = (string) $this->ask('Email login pemilik');
            }
        }

        $passwordInput = $this->option('password');
        if ((! is_string($passwordInput) || $passwordInput === '') && $this->input->isInteractive()) {
            $passwordInput = (string) $this->secret('Kata sandi baru (min. 8 karakter, huruf & angka)');
        }

        $nameInput = $this->option('name');
        if ((! is_string($nameInput) || trim($nameInput) === '') && ! $user) {
            $nameInput = $this->input->isInteractive()
                ? (string) $this->ask('Nama pemilik', 'Pemilik Toko')
                : 'Pemilik Toko';
        }

        $validator = Validator::make([
            'email' => trim((string) $emailInput),
            'password' => (string) $passwordInput,
        ], [
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
        ], [
            'email.required' => 'Email wajib diisi.',
            'email.email' => 'Format email tidak valid.',
            'password.required' => 'Kata sandi baru wajib diisi (opsi --password=...).',
            'password.min' => 'Kata sandi minimal 8 karakter.',
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $msg) {
                $this->error($msg);
            }

            return self::FAILURE;
        }

        $validated = $validator->validated();
        $hashed = Hash::make($validated['password']);

        if ($user) {
            $user->forceFill([
                'name' => is_string($nameInput) && trim($nameInput) !== '' ? trim($nameInput) : $user->name,
                'email' => $validated['email'],
                'password' => $hashed,
                'remember_token' => Str::random(60),
            ])->save();
        } else {
            $user = User::query()->create([
                'name' => trim((string) $nameInput),
                'email' => $validated['email'],
                'password' => $hashed,
                'email_verified_at' => now(),
            ]);
        }

        RateLimiter::clear(Str::transliterate(Str::lower($user->email).'|127.0.0.1'));
        $this->info("Kredensial akun pemilik ({$user->email}) berhasil disetel ulang.");

        return self::SUCCESS;
    }
}
