<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OwnerResetPasswordNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $token,
    ) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $frontendUrl = rtrim((string) config('shopee.frontend_url'), '/');
        $email = method_exists($notifiable, 'getEmailForPasswordReset')
            ? $notifiable->getEmailForPasswordReset()
            : ($notifiable->email ?? '');

        $resetUrl = $frontendUrl.'/reset-password?'.http_build_query([
            'token' => $this->token,
            'email' => $email,
        ]);

        return (new MailMessage())
            ->subject('Atur Ulang Kata Sandi Dashboard Toko')
            ->greeting('Halo,')
            ->line('Kami menerima permintaan untuk mengatur ulang kata sandi akun dashboard toko Anda.')
            ->action('Atur Ulang Kata Sandi', $resetUrl)
            ->line('Tautan ini berlaku selama 60 menit.')
            ->line('Jika Anda tidak meminta pengaturan ulang ini, abaikan email ini.');
    }
}
