<?php

declare(strict_types=1);

use App\Services\PublicAddressResolver;

it('refuses addresses that are not public', function (string $host) {
    expect((new PublicAddressResolver)->resolve($host))->toBeNull();
})->with([
    '127.0.0.1', '10.0.0.1', '172.16.5.4', '192.168.1.1', '169.254.169.254', '0.0.0.0',
    '100.64.0.1', '224.0.0.1', '[::1]', '::ffff:127.0.0.1', 'fd00::1', 'fe80::1', 'localhost',
]);

it('returns a public address unchanged', function (string $host, string $expected) {
    expect((new PublicAddressResolver)->resolve($host))->toBe($expected);
})->with([
    ['93.184.216.34', '93.184.216.34'],
    ['[2606:2800:220:1::1]', '2606:2800:220:1::1'],
]);

/*
 * With a resolver that would call every name public, so only the check on the
 * written form of the host can refuse these.
 */
function everythingPublic(): PublicAddressResolver
{
    return new class extends PublicAddressResolver
    {
        protected function addresses(string $host): array
        {
            return filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ['93.184.216.34'];
        }
    };
}

it('refuses IPv6 forms that carry or tunnel to an internal address', function (string $host) {
    expect(everythingPublic()->resolve($host))->toBeNull();
})->with([
    '[64:ff9b::7f00:1]', '[64:ff9b:1::a00:1]', '[2002:7f00:1::]', '[2001::1]', '[::127.0.0.1]',
    '[::ffff:8.8.8.8]', '[fec0::1]', '[100::1]', '[2001:db8::1]', '192.0.0.192', '198.51.100.1',
]);

it('refuses hosts that curl may read differently', function (string $host) {
    expect(everythingPublic()->resolve($host))->toBeNull();
})->with([
    '2130706433', '0x7f000001', '127.1', '0177.0.0.1', '127.0.0.1.', '0x7f.0.0.0x1',
    '%31%32%37.0.0.1', 'exa mple.com', 'münchen.example', "example.com\n",
]);

it('accepts ordinary host names', function (string $host) {
    expect(everythingPublic()->resolve($host))->toBe('93.184.216.34');
})->with(['example.com', 'example.com.', 'sub_domain.example.co.uk', 'xn--mnchen-3ya.de', '123.example.com']);
