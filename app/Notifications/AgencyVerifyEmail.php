<?php

namespace App\Notifications;

use App\Notifications\Channels\TenantMailChannel;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class AgencyVerifyEmail extends VerifyEmail implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function via($notifiable): array
    {
        return [TenantMailChannel::class];
    }

    public function toMail($notifiable): MailMessage
    {
        $generator = clone app('url');
        $generator->forceRootUrl($notifiable->tenant->baseUrl());
        $generator->forceScheme('https');
        $url = $generator->temporarySignedRoute('verification.verify', now()->addMinutes(config('auth.verification.expire', 60)), [
            'id' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification()),
        ]);

        return (new MailMessage)->subject('Confirme seu e-mail — '.$notifiable->tenant->name)
            ->greeting('Olá!')->line('Confirme seu endereço de e-mail para acessar '.$notifiable->tenant->name.'.')
            ->action('Confirmar e-mail', $url)->salutation($notifiable->tenant->name)
            ->view('mail.agency-action', [
                'brand' => $notifiable->tenant->publicBrand(), 'body' => 'Confirme seu endereço de e-mail para acessar a plataforma.',
                'actionText' => 'Confirmar e-mail', 'actionUrl' => $url,
            ]);
    }
}
