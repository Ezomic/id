<?php

declare(strict_types=1);

namespace App\Services;

use Symfony\Component\HttpFoundation\IpUtils;

class PublicAddressResolver
{
    /**
     * Not reserved in PHP's filter, but never a public website either:
     * carrier-grade NAT, protocol assignments, documentation, benchmarking,
     * 6to4 relay and multicast, plus the IPv6 ranges inside global unicast
     * that tunnel to an IPv4 address or are not routed.
     */
    private const EXTRA_BLOCKED = [
        '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4',
        '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20',
    ];

    /**
     * An address to connect to for $host, or null when it resolves to nothing
     * or to anything that is not public. Every address must pass, so a name
     * with one public and one internal record cannot be used to reach the
     * internal one.
     */
    public function resolve(string $host): ?string
    {
        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP) === false && ! $this->isHostName($host)) {
            return null;
        }

        $addresses = $this->addresses($host);

        if ($addresses === []) {
            return null;
        }

        foreach ($addresses as $address) {
            if (! $this->isPublic($address)) {
                return null;
            }
        }

        return $addresses[0];
    }

    /**
     * @return list<string>
     */
    protected function addresses(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $v4 = gethostbynamel($host) ?: [];
        $v6 = array_filter(
            array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
            fn (mixed $address): bool => is_string($address),
        );

        return array_values(array_unique([...$v4, ...$v6]));
    }

    /**
     * Only plain ASCII names whose last label starts with a letter. Anything
     * else (2130706433, 127.1, 0x7f.0.0.1, percent-encoding) is something curl
     * may read differently from this check, and then the pin would not apply.
     */
    private function isHostName(string $host): bool
    {
        return preg_match('/^(?:[a-z0-9_-]+\.)*[a-z][a-z0-9_-]*\.?$/iD', $host) === 1;
    }

    private function isPublic(string $address): bool
    {
        // Only 2000::/3 is global unicast; this drops NAT64, site-local and the rest.
        if (str_contains($address, ':') && ! IpUtils::checkIp($address, '2000::/3')) {
            return false;
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
            && ! IpUtils::checkIp($address, self::EXTRA_BLOCKED);
    }
}
