<?php

namespace App\Services\Webhooks;

use InvalidArgumentException;

/**
 * SSRF guard for tenant-controlled webhook URLs and configured provider URLs.
 * DNS is resolved here and the cURL connection is pinned to the validated
 * public address (CURLOPT_RESOLVE), closing the rebinding gap. Production
 * egress controls should still block private ranges at the network layer.
 */
final class WebhookUrlPolicy
{
    /**
     * Validate a webhook/provider URL and return cURL options that pin the
     * request to the public address checked here. This closes the DNS-rebinding
     * gap between validation and the subsequent HTTP connection.
     *
     * @return array<string, array<int, mixed>>
     */
    public function assertPublicHttps(string $url): array
    {
        $parts = parse_url($url);
        $requestHost = strtolower((string) ($parts['host'] ?? ''));
        $host = rtrim($requestHost, '.');
        $port = (int) ($parts['port'] ?? 443);

        if (! $parts || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || $requestHost === '' || $requestHost !== $host
            || isset($parts['user']) || isset($parts['pass'])
            || $port !== 443) {
            throw new InvalidArgumentException('Webhook URL must be a public HTTPS destination on port 443.');
        }
        $host = trim($host, '[]');
        if ($host === 'localhost' || (str_contains($host, '.') === false && ! filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))
            || preg_match('/\.(local|internal|localhost|test)$/', $host)) {
            throw new InvalidArgumentException('Webhook destination hostname is not permitted.');
        }

        if (app()->environment('testing') && str_ends_with($host, '.example')) {
            return [];
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->resolve($host);
        if ($addresses === []) {
            throw new InvalidArgumentException('Webhook destination hostname could not be resolved.');
        }

        return $this->pinnedResolveOptions($requestHost, $port, $addresses);
    }

    /**
     * @param array<int, string> $addresses
     * @return array<string, array<int, mixed>>
     */
    public function pinnedResolveOptions(string $host, int $port, array $addresses): array
    {
        if ($addresses === []) {
            throw new InvalidArgumentException('Webhook destination hostname could not be resolved.');
        }

        foreach ($addresses as $ip) {
            if (! $this->isPublicIp($ip)) {
                throw new InvalidArgumentException('Webhook destination resolves to a non-public address.');
            }
        }

        // IP-literal URLs are already pinned by their URL; hostname URLs must
        // be pinned to the first address that passed the public-IP checks.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [];
        }

        if (! extension_loaded('curl') || ! defined('CURLOPT_RESOLVE')) {
            throw new InvalidArgumentException('Secure webhook delivery requires the PHP cURL extension.');
        }

        $address = $addresses[0];
        if (str_contains($address, ':')) {
            $address = '['.$address.']';
        }

        return ['curl' => [CURLOPT_RESOLVE => [$host.':'.$port.':'.$address]]];
    }

    private function isPublicIp(string $ip): bool
    {
        // Unwrap IPv4-mapped / IPv4-compatible IPv6 (::ffff:a.b.c.d) — PHP's
        // NO_PRIV_RANGE/NO_RES_RANGE flags pass these, but the OS routes
        // them to the embedded IPv4 address.
        if (str_contains($ip, ':')) {
            $packed = @inet_pton($ip);
            if ($packed === false) return false;
            if (str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff")
                || str_starts_with($packed, str_repeat("\x00", 12))) {
                $ip = inet_ntop(substr($packed, 12));
            } else {
                // Reject loopback, link-local, unique-local, multicast, documentation.
                $first = ord($packed[0]);
                $second = ord($packed[1]);
                if ($ip === '::1' || $ip === '::') return false;
                if ($first === 0xfe && ($second & 0xc0) === 0x80) return false; // fe80::/10
                if (($first & 0xfe) === 0xfc) return false; // fc00::/7
                if ($first === 0xff) return false; // multicast
                if ($first === 0x00 && $second === 0x64 && ord($packed[2]) === 0xff && ord($packed[3]) === 0x9b) return false; // 64:ff9b::/96 NAT64 embeds an IPv4 target
                if ($first === 0x20 && $second === 0x01 && ord($packed[2]) === 0x0d && ord($packed[3]) === 0xb8) return false; // 2001:db8::/32
                return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            }
        }
        $long = ip2long($ip);
        if ($long === false) return false;
        // CGNAT 100.64.0.0/10 and benchmarking 198.18.0.0/15 pass PHP's flags.
        if (($long & 0xffc00000) === 0x64400000) return false;
        if (($long & 0xfffe0000) === 0xc6120000) return false;
        if (($long & 0xffffff00) === 0xc0000000) return false; // 192.0.0.0/24 special-purpose
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    private function resolve(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $ips = [];
        foreach ($records as $record) {
            if (! empty($record['ip'])) $ips[] = $record['ip'];
            if (! empty($record['ipv6'])) $ips[] = $record['ipv6'];
        }

        return array_values(array_unique($ips));
    }
}
