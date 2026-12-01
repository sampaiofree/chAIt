<?php

namespace App\Services\Tenancy;

use App\Models\Tenant;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TenantMailer
{
    public function send(Tenant $tenant, string $recipient, string $subject, string $body, bool $html = false): void
    {
        if (! $tenant->isAgency()) {
            $mailer = app(MailManager::class)->mailer();
            $callback = fn ($message) => $message->to($recipient)->subject($subject);
        } else {
            $settings = $tenant->smtp_settings;
            if (! $settings || empty($settings['password'])) {
                throw new RuntimeException('Configure o SMTP da agência para enviar e-mails.');
            }
            $host = $settings['host'];
            $records = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : array_values(array_filter(array_map(
                fn ($record) => $record['ip'] ?? $record['ipv6'] ?? null,
                dns_get_record($host, DNS_A | DNS_AAAA) ?: [],
            )));
            if (! $records) {
                throw new RuntimeException('Servidor SMTP indisponível.');
            }
            foreach ($records as $address) {
                if (! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                    throw new RuntimeException('O SMTP deve usar um endereço público.');
                }
            }
            $mailer = app(MailManager::class)->build([
                'transport' => 'smtp', 'scheme' => $settings['security'] === 'ssl' ? 'smtps' : 'smtp',
                'host' => $records[0], 'port' => $settings['port'],
                'username' => $settings['username'], 'password' => $settings['password'],
                'timeout' => 10, 'require_tls' => true,
            ]);
            $transport = $mailer->getSymfonyTransport();
            $transport->setRequireTls(true);
            $transport->getStream()->setStreamOptions(['ssl' => ['peer_name' => $host, 'verify_peer' => true, 'verify_peer_name' => true]]);
            $callback = fn ($message) => $message->to($recipient)->from($settings['from_address'], $settings['from_name'])->subject($subject);
        }
        try {
            $html ? $mailer->html($body, $callback) : $mailer->raw($body, $callback);
        } finally {
            if ($tenant->isAgency()) {
                $mailer->getSymfonyTransport()->stop();
            }
        }
    }

    public function safelySend(Tenant $tenant, string $recipient, string $subject, string $body): bool
    {
        try {
            $this->send($tenant, $recipient, $subject, $body);

            return true;
        } catch (\Throwable) {
            Log::warning('Tenant email delivery failed.', ['tenant_id' => $tenant->id]);

            return false;
        }
    }
}
