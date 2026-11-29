<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Mettr\Laravel\VisitorIp;

/**
 * @param  array<string, string>  $headers
 */
function relayed(string $relay, array $headers = []): Request
{
    $server = ['REMOTE_ADDR' => $relay];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return Request::create('https://shop.test/', server: $server);
}

it('takes the visitor from CF-Connecting-IP on a request Cloudflare relayed', function (): void {
    expect(VisitorIp::of(relayed('104.23.175.12', ['CF-Connecting-IP' => '203.0.113.9'])))->toBe('203.0.113.9')
        ->and(VisitorIp::of(relayed('2a06:98c0::1', ['CF-Connecting-IP' => '2001:db8::7'])))->toBe('2001:db8::7');
});

it('keeps the request\'s own address when Cloudflare did not relay it', function (): void {
    expect(VisitorIp::of(relayed('198.51.100.4', ['CF-Connecting-IP' => '203.0.113.9'])))->toBe('198.51.100.4')
        ->and(VisitorIp::of(relayed('104.23.175.12')))->toBe('104.23.175.12')
        ->and(VisitorIp::of(relayed('104.23.175.12', ['CF-Connecting-IP' => 'not an address'])))->toBe('104.23.175.12');
});
