<?php

declare(strict_types=1);

use Eidos\Forms\Exceptions\WebhookSecurityException;
use Eidos\Forms\Support\WebhookUrlGuard;

it('accepts valid public HTTPS URLs and returns the pinned IPv4 address', function (): void {
    $guard = new WebhookUrlGuard(static fn (string $host): array => ['93.184.216.34']);

    $result = $guard->assertSafe('https://Hooks.Example.COM./webhook?token=abc');

    expect($result)->toBe([
        'url' => 'https://hooks.example.com/webhook?token=abc',
        'scheme' => 'https',
        'host' => 'hooks.example.com',
        'port' => 443,
        'pinnedIp' => '93.184.216.34',
    ]);
});

it('prefers IPv4 over IPv6 for pinnedIp and falls back to IPv6 when no IPv4 exists', function (): void {
    $mixedGuard = new WebhookUrlGuard(static fn (): array => [
        '2606:2800:220:1:248:1893:25c8:1946',
        '93.184.216.34',
    ]);
    expect($mixedGuard->assertSafe('https://hooks.example.com/in')['pinnedIp'])->toBe('93.184.216.34');

    $ipv6OnlyGuard = new WebhookUrlGuard(static fn (): array => ['2606:2800:220:1:248:1893:25c8:1946']);
    expect($ipv6OnlyGuard->assertSafe('https://hooks.example.com/in')['pinnedIp'])
        ->toBe('2606:2800:220:1:248:1893:25c8:1946');
});

it('accepts valid public IPv4, IPv6, and public IPv4-mapped IPv6 literals', function (string $url, string $expectedHost, string $expectedIp): void {
    $guard = new WebhookUrlGuard(static fn (): array => []);

    $result = $guard->assertSafe($url);

    expect($result['host'])->toBe($expectedHost);
    expect($result['pinnedIp'])->toBe($expectedIp);
})->with([
    'public ipv4' => ['https://93.184.216.34/hook', '93.184.216.34', '93.184.216.34'],
    'public ipv6' => ['https://[2606:2800:220:1:248:1893:25c8:1946]/hook', '2606:2800:220:1:248:1893:25c8:1946', '2606:2800:220:1:248:1893:25c8:1946'],
    'public mapped ipv4' => ['https://[::ffff:93.184.216.34]/hook', '::ffff:93.184.216.34', '::ffff:93.184.216.34'],
]);

it('normalizes IDN hostnames to ASCII punycode before DNS lookup', function (): void {
    $capturedHost = null;
    $guard = new WebhookUrlGuard(static function (string $host) use (&$capturedHost): array {
        $capturedHost = $host;

        return ['93.184.216.34'];
    });

    $result = $guard->assertSafe('https://bücher.example/webhook');

    expect($capturedHost)->toBe('xn--bcher-kva.example');
    expect($result['host'])->toBe('xn--bcher-kva.example');
    expect($result['url'])->toBe('https://xn--bcher-kva.example/webhook');
});

it('rejects HTTP by default and allows HTTP only when allow_http is explicitly true', function (): void {
    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);

    expect(static fn () => $guard->assertSafe('http://hooks.example.com/in'))
        ->toThrow(WebhookSecurityException::class);

    $allowed = $guard->assertSafe('http://hooks.example.com/in', ['allow_http' => true]);
    expect($allowed['scheme'])->toBe('http');
    expect($allowed['port'])->toBe(80);

    expect(static fn () => $guard->assertSafe('http://hooks.example.com/in', [
        'allow_http' => true,
        'allowed_ports' => [443],
    ]))->toThrow(WebhookSecurityException::class);
});

it('rejects disallowed schemes, userinfo credentials, malformed URLs, and disallowed ports', function (string $url): void {
    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);

    $exception = null;
    try {
        $guard->assertSafe($url);
    } catch (WebhookSecurityException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(WebhookSecurityException::class);
    expect($exception?->statusCode)->toBe(422);
    expect($exception?->errorCode)->toBe('ssrf_blocked');
})->with([
    'empty string' => [''],
    'missing scheme' => ['hooks.example.com/in'],
    'crlf control char' => ["https://hooks.example.com/in\r\nX-Injected: 1"],
    'ftp scheme' => ['ftp://hooks.example.com/file'],
    'file scheme' => ['file:///etc/passwd'],
    'gopher scheme' => ['gopher://127.0.0.1:6379/'],
    'user and password' => ['https://user:pass@hooks.example.com/in'],
    'username only' => ['https://user@hooks.example.com/in'],
    'empty userinfo' => ['https://@hooks.example.com/in'],
    'colon userinfo' => ['https://:@hooks.example.com/in'],
    'backslash authority confusion' => ['https://hooks.example.com\@127.0.0.1/in'],
    'ipv6 zone identifier' => ['https://[fe80::1%25eth0]/in'],
    'redis port 6379' => ['https://hooks.example.com:6379/in'],
    'http port 80 over https' => ['https://hooks.example.com:80/in'],
    'alt port 8080' => ['https://hooks.example.com:8080/in'],
    'obfuscated decimal ipv4' => ['https://2130706433/in'],
    'obfuscated octal ipv4' => ['https://0177.0.0.1/in'],
    'obfuscated hex ipv4' => ['https://0x7f000001/in'],
    'obfuscated dotted hex ipv4' => ['https://0x7f.0.0.1/in'],
    'obfuscated short ipv4' => ['https://127.1/in'],
    'obfuscated 3-part ipv4' => ['https://127.0.1/in'],
    'localhost' => ['https://localhost/in'],
    'localhost trailing dot' => ['https://localhost./in'],
    'subdomain localhost' => ['https://api.localhost/in'],
    'dot local' => ['https://service.local/in'],
    'dot internal' => ['https://metadata.internal/in'],
]);

it('rejects all blocked IPv4, IPv6, and IPv4-mapped IPv6 CIDR ranges', function (string $ip): void {
    $guard = new WebhookUrlGuard(static fn (): array => [$ip]);

    $url = str_contains($ip, ':') ? "https://[{$ip}]/hook" : "https://{$ip}/hook";

    expect(static fn () => $guard->assertSafe($url))
        ->toThrow(WebhookSecurityException::class);

    expect(static fn () => $guard->assertSafe('https://hooks.example.com/hook'))
        ->toThrow(WebhookSecurityException::class);
})->with([
    'ipv4 unspecified' => ['0.0.0.0'],
    'ipv4 rfc1918 10/8' => ['10.0.0.5'],
    'ipv4 cgnat' => ['100.64.0.1'],
    'ipv4 loopback' => ['127.0.0.1'],
    'ipv4 loopback upper' => ['127.255.255.254'],
    'ipv4 aws imds' => ['169.254.169.254'],
    'ipv4 ecs metadata' => ['169.254.170.2'],
    'ipv4 rfc1918 172.16/12' => ['172.16.0.1'],
    'ipv4 rfc1918 172.31/12' => ['172.31.255.254'],
    'ipv4 ietf protocol' => ['192.0.0.1'],
    'ipv4 test-net-1' => ['192.0.2.1'],
    'ipv4 rfc1918 192.168/16' => ['192.168.1.1'],
    'ipv4 benchmarking' => ['198.18.0.1'],
    'ipv4 test-net-2' => ['198.51.100.1'],
    'ipv4 test-net-3' => ['203.0.113.1'],
    'ipv4 multicast' => ['224.0.0.1'],
    'ipv4 reserved' => ['240.0.0.1'],
    'ipv4 broadcast' => ['255.255.255.255'],
    'ipv6 unspecified' => ['::'],
    'ipv6 loopback' => ['::1'],
    'ipv6 nat64 well-known' => ['64:ff9b::1'],
    'ipv6 nat64 local' => ['64:ff9b:1::1'],
    'ipv6 discard' => ['100::1'],
    'ipv6 documentation' => ['2001:db8::1'],
    'ipv6 ula fc00' => ['fc00::1'],
    'ipv6 aws imds' => ['fd00:ec2::254'],
    'ipv6 link-local' => ['fe80::1'],
    'ipv6 multicast' => ['ff02::1'],
    'ipv4-mapped loopback' => ['::ffff:127.0.0.1'],
    'ipv4-mapped aws imds' => ['::ffff:169.254.169.254'],
    'ipv4-mapped rfc1918 10/8' => ['::ffff:10.0.0.1'],
    'ipv4-mapped rfc1918 192.168/16' => ['::ffff:192.168.1.1'],
    'ipv4-mapped hex loopback' => ['::ffff:7f00:1'],
    'ipv6 ipv4-compatible loopback' => ['::127.0.0.1'],
    'ipv6 ipv4-compatible public' => ['::93.184.216.34'],
    'ipv6 ipv4-translated' => ['::ffff:0:93.184.216.34'],
    'ipv6 6to4' => ['2002:7f00:1::1'],
    'ipv6 teredo' => ['2001::1'],
    'ipv6 site-local deprecated' => ['fec0::1'],
    'ipv6 benchmarking' => ['2001:2::1'],
    'ipv6 orchid' => ['2001:10::1'],
    'ipv6 orchidv2' => ['2001:20::1'],
]);

it('fails closed when non-empty allowed_hosts contains invalid entries or normalizes to empty', function (mixed $allowedHosts): void {
    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);

    expect(static fn () => $guard->assertSafe('https://hooks.example.com/in', ['allowed_hosts' => $allowedHosts]))
        ->toThrow(WebhookSecurityException::class);
})->with([
    'non-array string' => ['hooks.example.com'],
    'non-string entry' => [[123]],
    'empty string entry' => [['']],
    'whitespace only' => [['   ']],
    'bare wildcard' => [['*']],
    'wildcard dot empty' => [['*.']],
    'mid-label wildcard' => [['hooks.*.example.com']],
    'partial wildcard' => [['*example.com']],
    'double wildcard' => [['*.*.example.com']],
    'mixed valid and invalid' => [['hooks.example.com', 'bad*pattern.com']],
]);

it('fails closed when DNS resolution returns zero IPs or invalid IPs', function (array $resolvedIps): void {
    $guard = new WebhookUrlGuard(static fn (): array => $resolvedIps);

    $exception = null;
    try {
        $guard->assertSafe('https://hooks.example.com/in');
    } catch (WebhookSecurityException $caught) {
        $exception = $caught;
    }

    expect($exception)->toBeInstanceOf(WebhookSecurityException::class);
    expect($exception?->statusCode)->toBe(422);
    expect($exception?->errorCode)->toBe('dns_resolution_failed');
})->with([
    'empty dns response' => [[]],
    'invalid ip string' => [['not-an-ip']],
]);

it('fails closed when any resolved DNS record is blocked even if another is public', function (array $resolvedIps): void {
    $guard = new WebhookUrlGuard(static fn (): array => $resolvedIps);

    expect(static fn () => $guard->assertSafe('https://hooks.example.com/in'))
        ->toThrow(WebhookSecurityException::class);
})->with([
    'public plus ipv4 loopback' => [['93.184.216.34', '127.0.0.1']],
    'public plus ipv6 imds' => [['93.184.216.34', 'fd00:ec2::254']],
    'public plus mapped metadata' => [['93.184.216.34', '::ffff:169.254.169.254']],
]);

it('enforces exact and strict label-boundary wildcard host allowlists', function (): void {
    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);
    $options = ['allowed_hosts' => ['*.example.com', 'partner.org']];

    expect($guard->assertSafe('https://hooks.example.com/in', $options)['host'])->toBe('hooks.example.com');
    expect($guard->assertSafe('https://a.b.example.com/in', $options)['host'])->toBe('a.b.example.com');
    expect($guard->assertSafe('https://partner.org/in', $options)['host'])->toBe('partner.org');

    expect(static fn () => $guard->assertSafe('https://evil-example.com/in', $options))
        ->toThrow(WebhookSecurityException::class);
    expect(static fn () => $guard->assertSafe('https://example.com/in', $options))
        ->toThrow(WebhookSecurityException::class);
    expect(static fn () => $guard->assertSafe('https://sub.partner.org/in', $options))
        ->toThrow(WebhookSecurityException::class);
});

it('enforces custom allowed_ports and blocked_cidrs and fails closed on malformed CIDRs', function (): void {
    $guard = new WebhookUrlGuard(static fn (): array => ['93.184.216.34']);

    expect($guard->assertSafe('https://hooks.example.com:8443/in', ['allowed_ports' => [8443]])['port'])->toBe(8443);

    expect(static fn () => $guard->assertSafe('https://hooks.example.com/in', ['allowed_ports' => [8443]]))
        ->toThrow(WebhookSecurityException::class);

    expect(static fn () => $guard->assertSafe('https://hooks.example.com/in', ['blocked_cidrs' => ['93.184.216.0/24']]))
        ->toThrow(WebhookSecurityException::class);

    expect(static fn () => $guard->assertSafe('https://hooks.example.com/in', ['blocked_cidrs' => ['invalid-cidr']]))
        ->toThrow(WebhookSecurityException::class);
});

it('allows private networks and local hosts when allow_private_networks is true while still blocking obfuscated IPv4', function (): void {
    $guard = new WebhookUrlGuard(static fn (): array => ['10.0.0.5']);
    $options = ['allow_private_networks' => true];

    expect($guard->assertSafe('https://localhost/in', $options)['host'])->toBe('localhost');
    expect($guard->assertSafe('https://service.internal/in', $options)['pinnedIp'])->toBe('10.0.0.5');
    expect($guard->assertSafe('https://127.0.0.1/in', $options)['pinnedIp'])->toBe('127.0.0.1');
    expect($guard->assertSafe('https://[fd00:ec2::254]/in', $options)['pinnedIp'])->toBe('fd00:ec2::254');

    expect(static fn () => $guard->assertSafe('https://2130706433/in', $options))
        ->toThrow(WebhookSecurityException::class);
    expect(static fn () => $guard->assertSafe('https://0177.0.0.1/in', $options))
        ->toThrow(WebhookSecurityException::class);
    expect(static fn () => $guard->assertSafe('https://0x7f000001/in', $options))
        ->toThrow(WebhookSecurityException::class);
    expect(static fn () => $guard->assertSafe('http://localhost/in', $options))
        ->toThrow(WebhookSecurityException::class);
});
