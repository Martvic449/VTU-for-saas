<?php

namespace App\Services\Developers;

/** Exact-IP and CIDR allowlist validation/matching for developer API keys. */
final class IpAllowlist
{
    public function isValidEntry(mixed $entry): bool
    {
        if (! is_string($entry) || $entry === '' || strlen($entry) > 64) return false;
        if (! str_contains($entry, '/')) return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        [$ip, $prefix] = explode('/', $entry, 2);
        if (! ctype_digit($prefix)) return false;
        $packed = @inet_pton($ip);
        if ($packed === false) return false;
        $max = strlen($packed) * 8;
        return (int) $prefix >= 0 && (int) $prefix <= $max;
    }

    /** @param array<int,mixed> $allowlist */
    public function allows(?string $ip, array $allowlist): bool
    {
        if ($allowlist === []) return true;
        if (! $ip) return false;
        foreach ($allowlist as $entry) {
            if (! is_string($entry)) continue;
            if (! str_contains($entry, '/')) {
                if (hash_equals($entry, $ip)) return true;
                continue;
            }
            [$network, $prefix] = explode('/', $entry, 2);
            if (str_contains($network, ':') !== str_contains($ip, ':')) continue;
            $ipPacked = @inet_pton($ip);
            $networkPacked = @inet_pton($network);
            if ($ipPacked === false || $networkPacked === false || strlen($ipPacked) !== strlen($networkPacked)) continue;
            $bits = (int) $prefix;
            $bytes = intdiv($bits, 8);
            $remaining = $bits % 8;
            if ($bytes > 0 && substr($ipPacked, 0, $bytes) !== substr($networkPacked, 0, $bytes)) continue;
            if ($remaining === 0) return true;
            $mask = (0xff << (8 - $remaining)) & 0xff;
            if ((ord($ipPacked[$bytes]) & $mask) === (ord($networkPacked[$bytes]) & $mask)) return true;
        }
        return false;
    }
}
