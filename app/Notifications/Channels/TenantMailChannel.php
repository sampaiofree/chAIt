<?php

namespace App\Notifications\Channels;

use App\Services\Tenancy\TenantMailer;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

class TenantMailChannel
{
    public function send($notifiable, Notification $notification): void
    {
        $message = $notification->toMail($notifiable);
        try {
            app(TenantMailer::class)->send($notifiable->tenant, $notifiable->email, $message->subject, (string) $message->render(), true);
        } catch (\Throwable) {
            // Recovery must never reveal an account or fall back to Chait mail.
            Log::warning('Tenant notification delivery failed.', ['tenant_id' => $notifiable->tenant_id]);
        }
    }
}
