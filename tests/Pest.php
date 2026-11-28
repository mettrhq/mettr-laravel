<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mettr\Laravel\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature', 'Unit');

/**
 * mettr, taking every batch.
 */
function fakeMettr(): void
{
    Http::fake(['mettr.test/*' => Http::response(['accepted' => 1], 202)]);
}

/**
 * Every event sent to the fake mettr, in order.
 *
 * @return list<array<string, mixed>>
 */
function sentEvents(): array
{
    /** @var list<array<string, mixed>> */
    return Http::recorded()
        ->flatMap(fn (array $pair): array => (array) ($pair[0]['events'] ?? []))
        ->values()
        ->all();
}
