<?php

declare(strict_types=1);

namespace Mettr\Laravel;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The visitor's address, not the edge node relaying the request.
 *
 * Behind Cloudflare and a proxy of the host's own (Traefik, nginx), with
 * trustProxies(at: '*'), Request::ip() settles on the Cloudflare node: every
 * visitor would be placed where the node is and would turn into a new
 * visitor each time Cloudflare routed them through another one.
 *
 * CF-Connecting-IP names the address Cloudflare took the request from. It
 * counts only when the request came from Cloudflare: one sent to the server
 * directly could name any address.
 */
final class VisitorIp
{
    /** Cloudflare's addresses, from cloudflare.com/ips (October 2026). */
    public const array CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    public static function of(Request $request): ?string
    {
        $relay = $request->ip();
        $connecting = $request->header('CF-Connecting-IP');

        if ($relay !== null
            && is_string($connecting)
            && filter_var($connecting, FILTER_VALIDATE_IP) !== false
            && IpUtils::checkIp($relay, self::CLOUDFLARE)) {
            return $connecting;
        }

        return $relay;
    }
}
