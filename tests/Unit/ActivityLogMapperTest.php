<?php

declare(strict_types=1);

use Mettr\Laravel\ActivityLogMapper;

/**
 * @param  array<array-key, mixed>  $properties
 * @return object{id: int|string, log_name: ?string, description: ?string, properties: ?string, causer_id: int|string|null, causer_type: ?string, subject_type: ?string, subject_id: int|string|null, created_at: string}
 */
function activityRow(?string $log, ?string $description, array $properties = [], int|string|null $causer = null, int $id = 42): object
{
    return (object) [
        'id' => $id,
        'log_name' => $log,
        'description' => $description,
        'properties' => (string) json_encode($properties),
        'causer_id' => $causer,
        'causer_type' => $causer === null ? null : 'App\\Models\\User',
        'subject_type' => null,
        'subject_id' => null,
        'created_at' => '2026-03-01 12:00:00',
    ];
}

it('maps a page view with its request context, keeping the rest as props', function (): void {
    $event = (new ActivityLogMapper)->map(activityRow('navigation', 'page_view', [
        'url' => 'https://example.com/pricing',
        'referrer' => 'https://google.com/',
        'ip' => '203.0.113.9',
        'user_agent' => 'Mozilla/5.0',
        'asn' => 13335,
        'country' => 'UA',
        'city' => 'Kyiv',
        'route' => 'pricing',
    ], causer: 5));

    expect($event)->toBe([
        'type' => 'pageview',
        'source_id' => 'activity_log:42',
        'ts' => '2026-03-01T12:00:00.000000Z',
        'url' => 'https://example.com/pricing',
        'referrer' => 'https://google.com/',
        'ip' => '203.0.113.9',
        'user_agent' => 'Mozilla/5.0',
        'user_id' => '5',
        'props' => ['route' => 'pricing'],
    ]);
});

it('takes navigation/view as a page view too', function (): void {
    $event = (new ActivityLogMapper)->map(activityRow('navigation', 'view', ['url' => 'https://example.com/']));

    expect($event['type'] ?? null)->toBe('pageview');
});

it('puts the subject of an entity view first in its props', function (): void {
    $row = activityRow('post', 'view', ['url' => 'https://example.com/posts/9', 'subject_type' => 'spoof', ...array_fill_keys(array_map(fn (int $index): string => 'p'.$index, range(1, 40)), 1)]);
    $row->subject_type = 'App\\Models\\Post';
    $row->subject_id = 9;

    $event = (new ActivityLogMapper)->map($row);
    $props = $event['props'] ?? [];

    expect($event)->toMatchArray(['type' => 'event', 'name' => 'post.view'])
        ->and($props)->toHaveCount(ActivityLogMapper::MAX_PROPS)
        ->and(array_slice($props, 0, 3))->toBe(['subject_type' => 'Post', 'subject_id' => '9', 'p1' => 1]);
});

it('maps errors, sign-ins and the app\'s own logs by name', function (?string $log, string $description, string $type, string $name): void {
    $event = (new ActivityLogMapper)->map(activityRow($log, $description));

    expect($event)->toMatchArray(['type' => $type, 'name' => $name]);
})->with([
    'not found' => ['error', 'not_found', 'error', '404'],
    'exception' => ['error', 'exception', 'error', 'exception'],
    'register' => ['auth', 'register', 'event', 'signup'],
    'login' => ['auth', 'login', 'event', 'login'],
    'nameless auth' => ['auth', '', 'event', 'auth'],
    'other log' => ['downloads', 'file', 'event', 'downloads.file'],
    'no log name' => [null, 'created', 'event', 'default.created'],
]);

it('keeps an exception\'s class only, as the SDK reports one', function (): void {
    $properties = [
        'class' => 'RuntimeException',
        'message' => 'No query results for user alice@example.com',
        'url' => 'https://example.com/checkout',
        'bot' => false,
    ];

    $exception = (new ActivityLogMapper)->map(activityRow('error', 'exception', $properties));
    $other = (new ActivityLogMapper)->map(activityRow('auth', 'exception', $properties));

    expect($exception['props'] ?? null)->toBe(['class' => 'RuntimeException'])
        ->and($exception['url'] ?? null)->toBe('https://example.com/checkout')
        ->and($other['props'] ?? null)->toBe(['class' => 'RuntimeException', 'message' => 'No query results for user alice@example.com', 'bot' => false]);
});

it('caps the name at 100 characters', function (): void {
    $event = (new ActivityLogMapper)->map(activityRow('auth', str_repeat('x', 150)));

    expect($event['name'] ?? null)->toHaveLength(100);
});

it('skips a page view without an address', function (): void {
    expect((new ActivityLogMapper)->map(activityRow('navigation', 'page_view', ['url' => ''])))->toBeNull();
});

it('reads created_at in the given zone and sends it in UTC', function (): void {
    $event = (new ActivityLogMapper)->map(activityRow('auth', 'login'), 'Europe/Kyiv');

    expect($event['ts'] ?? null)->toBe('2026-03-01T10:00:00.000000Z');
});

it('drops an address that is not one, and properties that are not JSON', function (): void {
    $mapper = new ActivityLogMapper;
    $row = activityRow('auth', 'login', ['ip' => 'unknown']);

    expect($mapper->map($row))->not->toHaveKey('ip');

    $row->properties = 'not json';

    expect($mapper->map($row))->toBe([
        'type' => 'event',
        'name' => 'login',
        'source_id' => 'activity_log:42',
        'ts' => '2026-03-01T12:00:00.000000Z',
    ]);
});

it('keeps props flat, named as mettr takes them and capped', function (): void {
    $properties = [
        'nested' => ['a' => 1],
        'bad name!' => 'x',
        'long' => str_repeat('y', 600),
        'count' => 3,
        'paid' => true,
        'note' => null,
        7 => 'numbered',
    ];

    foreach (range(1, 40) as $index) {
        $properties['extra_'.$index] = $index;
    }

    $props = (new ActivityLogMapper)->map(activityRow('shop', 'order', $properties))['props'] ?? [];

    expect($props)->toHaveCount(ActivityLogMapper::MAX_PROPS)
        ->and($props)->not->toHaveKeys(['nested', 'bad name!', '7'])
        ->and($props['long'])->toHaveLength(ActivityLogMapper::MAX_PROP_LENGTH)
        ->and($props)->toMatchArray(['count' => 3, 'paid' => true, 'note' => null]);
});

it('caps the user agent as mettr does', function (): void {
    $event = (new ActivityLogMapper)->map(activityRow('auth', 'login', ['user_agent' => str_repeat('a', 2000)]));

    expect($event['user_agent'] ?? null)->toHaveLength(1000);
});

it('sends no user for a row without a causer type', function (): void {
    $row = activityRow('auth', 'login', causer: 5);
    $row->causer_type = null;

    expect((new ActivityLogMapper)->map($row))->not->toHaveKey('user_id');
});
