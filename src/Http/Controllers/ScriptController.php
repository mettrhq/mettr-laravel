<?php

declare(strict_types=1);

namespace Livedash\Laravel\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * GET /_live/script.js: livedash's browser script, from your own domain.
 * Fetched once an hour and kept in your cache.
 */
final class ScriptController
{
    public const string CACHE_KEY = 'livedash:script';

    public function __invoke(): Response
    {
        /** @var string $endpoint */
        $endpoint = config('livedash.endpoint');

        $script = Cache::get(self::CACHE_KEY);

        if (! is_string($script)) {
            try {
                $response = Http::timeout(5)->get($endpoint.'/script.js');
                $script = $response->successful() ? $response->body() : null;
            } catch (Throwable) {
                $script = null;
            }

            if ($script === null) {
                // Try again in a minute; the page carries on without it.
                return $this->javascript('/* livedash is unavailable */', 60);
            }

            Cache::put(self::CACHE_KEY, $script, 3600);
        }

        return $this->javascript($script, 3600);
    }

    private function javascript(string $body, int $maxAge): Response
    {
        return new Response($body, 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age='.$maxAge,
        ]);
    }
}
