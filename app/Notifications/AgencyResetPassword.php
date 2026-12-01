<?php

namespace App\Notifications;

use App\Notifications\Channels\TenantMailChannel;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class AgencyResetPassword extends ResetPassword implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function via($notifiable): array
    {
        return [TenantMailChannel::class];
    }

    public function toMail($notifiable): MailMessage
    {
        $tenant = $notifiable->tenant;
        $url = $tenant->baseUrl().route('password.reset', ['token' => $this->token, 'email' => $notifiable->email], false);

        return (new MailMessage)->subject('Redefinir senha — '.$tenant->name)
            ->greeting('Olá!')->line('Recebemos uma solicitação para redefinir sua senha em '.$tenant->name.'.')
            ->action('Redefinir senha', $url)->line('Se você não solicitou esta alteração, ignore este e-mail.')
            ->salutation($tenant->name)->view('mail.agency-action', [
                'brand' => $tenant->publicBrand(), 'body' => 'Recebemos uma solicitação para redefinir sua senha.',
                'actionText' => 'Redefinir senha', 'actionUrl' => $url,
            ]);
    }
}
