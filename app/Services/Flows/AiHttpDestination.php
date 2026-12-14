<?php

namespace App\Services\Flows;

use RuntimeException;

class AiHttpDestination
{
    public function validUrl(string $url): bool
    {
        $parts = parse_url($url);

        return filter_var($url, FILTER_VALIDATE_URL) && is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ! isset($parts['query']) && ! isset($parts['fragment']) && ($parts['port'] ?? 443) === 443
            && ! preg_match('/[\x00-\x20\x7f\\\\]/', $url) && ! empty($parts['host']);
    }

    public function addresses(string $host): array
    {
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return [trim($host, '[]')];
        }
        $records = dns_get_record($host, DNS_A | DNS_AAAA);

        return array_values(array_filter(array_map(fn ($record) => $record['ip'] ?? $record['ipv6'] ?? null, $records ?: [])));
    }

    public function publicIp(string $ip): bool
    {
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }
        // IPv4 mapped/compatible IPv6 and transition mechanisms can tunnel private destinations.
        $bytes = inet_pton($ip);
        if (strlen($bytes) === 16) {
            return (ord($bytes[0]) & 0xE0) === 0x20
                && ! str_starts_with(strtolower($ip), '2001:')
                && ! str_starts_with(strtolower($ip), '2002:')
                && ! str_starts_with(strtolower($ip), '3fff:');
        }

        return ord($bytes[0]) < 224 && ! str_starts_with($ip, '192.88.99.');
    }

    public function resolve(string $url): array
    {
        if (! $this->validUrl($url)) {
            throw new RuntimeException('unsafe_destination');
        }
        $host = parse_url($url, PHP_URL_HOST);
        $addresses = $this->addresses($host);
        if ($addresses === [] || ! collect($addresses)->every(fn ($ip) => $this->publicIp($ip))) {
            throw new RuntimeException('unsafe_destination');
        }
        $ip = $addresses[0];

        // CURLOPT_RESOLVE preserves TLS hostname verification and pins the validated address.
        return ['host' => $host, 'ip' => $ip, 'resolve' => $host.':443:'.(str_contains($ip, ':') ? '['.$ip.']' : $ip)];
    }
}
