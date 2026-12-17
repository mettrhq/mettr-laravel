<?php

declare(strict_types=1);

namespace Mettr\Laravel\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Mettr\Laravel\Client;

/**
 * POST /_live/events: the browser script's events, through your own domain.
 *
 * They go on to mettr with the secret key, carrying what only your server
 * knows: the visitor's address and browser as they reached you, and the
 * signed-in user (so staff rules apply). Because they leave with the secret
 * key, only what a browser may say passes: the types pageview, event,
 * error (the page's JavaScript errors, js_error), engagement (how far a
 * page was read and how long, as it is left), vital (the page's Web Vitals,
 * as it is first hidden or left) and presence, and the fields type, name, url, referrer, props and automated.
 * A page cannot set a time, a user, an address or revenue through here.
 */
final class EventsController
{
    public const int MAX_BYTES = 64 * 1024;

    public const int MAX_EVENTS = 20;

    private const array FIELDS = ['type', 'name', 'url', 'referrer', 'props', 'automated'];

    private const array TYPES = ['pageview', 'event', 'error', 'engagement', 'vital', 'presence'];

    public function __invoke(Request $request, Client $client): JsonResponse
    {
        $raw = $request->getContent();

        if (mb_strlen($raw, '8bit') > self::MAX_BYTES) {
            return response()->json(['message' => 'The body is too large.'], 413);
        }

        $body = json_decode($raw, true);
        $publicKey = config('mettr.public_key');

        if (! is_string($publicKey) || $publicKey === '' || ! is_array($body) || ($body['key'] ?? null) !== $publicKey) {
            return response()->json(['message' => 'Not this site\'s key.'], 403);
        }

        unset($body['key']);
        $events = isset($body['events']) && is_array($body['events']) ? $body['events'] : [$body];
        $accepted = 0;

        foreach (array_slice(array_values($events), 0, self::MAX_EVENTS) as $event) {
            if (! is_array($event) || ! in_array($event['type'] ?? null, self::TYPES, true)) {
                continue;
            }

            $client->record([
                ...array_intersect_key($event, array_flip(self::FIELDS)),
                'url' => is_string($event['url'] ?? null) ? $event['url'] : null,
            ]);
            $accepted++;
        }

        return response()->json(['accepted' => $accepted], 202);
    }
}
