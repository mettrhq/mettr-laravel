<?php

declare(strict_types=1);

namespace Mettr\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Mettr\Laravel\Client;
use Symfony\Component\HttpFoundation\Response;

/**
 * On every web request: a crawler's becomes a crawl (its page and status),
 * a 404 becomes an error event (scanners probing dead URLs show up there,
 * never as visitors), and a sample of requests sends its response time.
 * mettr's own proxy path sends none of these (the browser's events it
 * passes on still go), nor a call to the app's MCP server (TrackMcp sends
 * it); a request mettr.ignore names sends nothing at all (Client::record).
 */
final readonly class TrackRequests
{
    public function __construct(private Client $client) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $started = microtime(true);
        $response = $next($request);

        /** @var string|null $proxy */
        $proxy = config('mettr.proxy_path');

        // A call to the app's MCP server (TrackMcp) is sent as one: the
        // assistant's user agent often names it (Claude-User), so it would
        // pass for a crawler too.
        if ($proxy !== null && $request->is($proxy.'/*') || Client::ignores($request) || $request->attributes->get('mettr.mcp') === true) {
            return $response;
        }

        if ($this->crawler($request)) {
            // Its status says a 404 too: no error beside it.
            $this->client->crawl($response->getStatusCode());
        } elseif ($response->getStatusCode() === 404 && config('mettr.track.not_found') === true) {
            $this->client->error('404');
        }

        /** @var float $sample */
        $sample = config('mettr.response_time_sample');

        if ($sample > 0 && mt_rand() / mt_getrandmax() < $sample) {
            // The request's own address, not the page that made it: the
            // time is the endpoint's.
            $this->client->event('response_time', [
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'route' => $request->route()?->getName() ?? $request->route()?->uri() ?? '(none)',
                'status' => $response->getStatusCode(),
            ], url: $request->fullUrl());
        }

        return $response;
    }

    private function crawler(Request $request): bool
    {
        /** @var string $pattern */
        $pattern = config('mettr.crawler_pattern');
        $agent = $request->userAgent();

        return config('mettr.track.crawlers') === true && $agent !== null && preg_match($pattern, $agent) === 1;
    }
}
