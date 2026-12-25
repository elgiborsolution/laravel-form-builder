<?php

namespace ESolution\DataSources\Support;

/** Blocks outbound HTTP to private, loopback, link-local and metadata addresses (SSRF). */
class OutboundUrlGuard
{
    public const BLOCKED_RANGES = [
        '0.0.0.0/8', '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16',
        '169.254.0.0/16', '100.64.0.0/10', '::/128', '::1/128', 'fc00::/7', 'fe80::/10',
    ];

    /**
     * Validate the URL and return the IP to connect to (null for allow-listed hosts).
     *
     * @throws \InvalidArgumentException
     */
    public static function check(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new \InvalidArgumentException('External API URL must be a valid HTTP(S) URL.');
        }

        $allowed = array_map('strtolower', (array) config('datasources.custom_api.allowed_hosts', []));
        if (in_array($host, $allowed, true)) {
            return null;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($ips === []) {
            throw new \InvalidArgumentException('External API host could not be resolved.');
        }

        foreach ($ips as $ip) {
            if (self::isBlocked($ip)) {
                throw new \InvalidArgumentException('External API host resolves to a private or reserved address.');
            }
        }

        return $ips[0];
    }

    public static function isBlocked(string $ip): bool
    {
        // IPv4-mapped IPv6 (::ffff:a.b.c.d) is checked as IPv4.
        if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $m) === 1) {
            $ip = $m[1];
        }

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        foreach (self::BLOCKED_RANGES as $range) {
            [$subnet, $bits] = explode('/', $range);
            $subnetPacked = inet_pton($subnet);
            if (strlen($subnetPacked) !== strlen($packed)) {
                continue;
            }
            $bytes = intdiv((int) $bits, 8);
            $remainder = (int) $bits % 8;
            if (strncmp($packed, $subnetPacked, $bytes) !== 0) {
                continue;
            }
            if ($remainder === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $remainder)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($subnetPacked[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    protected static function resolve(string $host): array
    {
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (! empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
