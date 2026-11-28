<?php

declare(strict_types=1);

namespace Mettr\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Mettr\Laravel\Client;
use Symfony\Component\HttpFoundation\Response;

/**
 * On every web request: a 404 becomes an error event (scanners probing dead
 * URLs show up there, never as visitors), and a sample of requests sends its
 * response time.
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

        if ($proxy !== null && $request->is($proxy.'/*')) {
            return $response;
        }

        if ($response->getStatusCode() === 404 && config('mettr.track.not_found') === true) {
            $this->client->error('404');
        }

        /** @var float $sample */
        $sample = config('mettr.response_time_sample');

        if ($sample > 0 && mt_rand() / mt_getrandmax() < $sample) {
            $this->client->event('response_time', [
                'ms' => (int) round((microtime(true) - $started) * 1000),
                'route' => $request->route()?->getName() ?? $request->route()?->uri() ?? '(none)',
                'status' => $response->getStatusCode(),
            ]);
        }

        return $response;
    }
}
