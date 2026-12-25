<?php

namespace ESolution\DataSources\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/** Blocks outbound HTTP to private, loopback, link-local and metadata addresses (SSRF). */
class OutboundUrlGuard
{
    /** Non-public IPv4 space (loopback, RFC1918, link-local/metadata, CGNAT, test, benchmark, multicast, reserved). */
    public const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    /** Non-public IPv6 space. Embedded-IPv4 forms are unwrapped and checked as IPv4 first. */
    public const BLOCKED_V6 = [
        '::/128', '::1/128', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
        '2001:db8::/32', '2001::/32', '64:ff9b:1::/48', '100::/64',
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
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }

        if (strlen($packed) === 16) {
            $embedded = self::embeddedIpv4($packed);
            if ($embedded !== null) {
                return IpUtils::checkIp($embedded, self::BLOCKED_V4);
            }

            return IpUtils::checkIp(inet_ntop($packed), self::BLOCKED_V6);
        }

        return IpUtils::checkIp(inet_ntop($packed), self::BLOCKED_V4);
    }

    /**
     * IPv4 address carried inside an IPv6 one: mapped (::ffff:0:0/96), compatible (::/96),
     * NAT64 (64:ff9b::/96) and 6to4 (2002::/16).
     */
    protected static function embeddedIpv4(string $packed): ?string
    {
        $prefix = substr($packed, 0, 12);

        if ($prefix === str_repeat("\0", 10) . "\xff\xff"
            || $prefix === str_repeat("\0", 12)
            || $prefix === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
            return inet_ntop(substr($packed, 12, 4));
        }

        if (substr($packed, 0, 2) === "\x20\x02") {
            return inet_ntop(substr($packed, 2, 4));
        }

        return null;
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
