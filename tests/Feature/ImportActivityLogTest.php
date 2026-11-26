<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Livedash\Laravel\Console\ImportActivityLog;

beforeEach(function (): void {
    Sleep::fake();

    Schema::create('activity_log', function (Blueprint $table): void {
        $table->id();
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->nullableMorphs('subject');
        $table->string('causer_type')->nullable();
        $table->unsignedBigInteger('causer_id')->nullable();
        $table->json('properties')->nullable();
        $table->timestamp('created_at')->nullable();
    });
});

/**
 * @param  array<string, mixed>  $properties
 */
function logRow(?string $log, string $description, array $properties = [], ?int $causer = null): void
{
    DB::table('activity_log')->insert([
        'log_name' => $log,
        'description' => $description,
        'causer_type' => $causer === null ? null : 'App\\Models\\User',
        'causer_id' => $causer,
        'properties' => json_encode($properties),
        'created_at' => '2026-03-01 12:00:00',
    ]);
}

it('sends the history to the import endpoint, leaving out what it was told to', function (): void {
    fakeLivedash();
    logRow('navigation', 'page_view', ['url' => 'https://shop.test/'], 3);
    logRow('response_times', 'request', ['ms' => 40]);
    logRow('navigation', 'page_view', ['url' => 'https://shop.test/admin'], 1);
    logRow(null, 'created');
    logRow('auth', 'login', causer: 3);
    logRow('navigation', 'page_view');
    logRow('edge_cache', 'cache_snapshot', ['hits' => 9]);

    $this->artisan('livedash:import-activity-log', ['--skip-causer' => '1, 2'])
        ->expectsOutputToContain('Sent 3 events, up to row 6.')
        ->assertSuccessful();

    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://livedash.test/api/v1/import');
    expect(array_column(sentEvents(), 'source_id'))->toBe(['activity_log:1', 'activity_log:4', 'activity_log:5']);
});

it('resumes after a row, in another zone and from another table and connection', function (): void {
    fakeLivedash();
    logRow('auth', 'login');
    logRow('auth', 'logout');

    $this->artisan('livedash:import-activity-log', [
        '--after' => 1,
        '--timezone' => 'Europe/Kyiv',
        '--table' => 'activity_log',
        '--connection' => 'testing',
        '--skip-log' => '',
    ])->assertSuccessful();

    expect(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0])->toMatchArray(['name' => 'logout', 'ts' => '2026-03-01T10:00:00.000000Z']);
});

it('sends a thousand at a time', function (): void {
    fakeLivedash();

    foreach (range(1, ImportActivityLog::BATCH + 1) as $index) {
        logRow('auth', 'login');
    }

    $this->artisan('livedash:import-activity-log')
        ->expectsOutputToContain('Sent 1001 events, up to row 1001.')
        ->assertSuccessful();

    Http::assertSentCount(2);
});

it('counts without sending on a dry run, even while off', function (): void {
    Http::fake();
    config(['livedash.enabled' => false]);

    foreach (range(1, ImportActivityLog::BATCH + 1) as $index) {
        logRow('auth', 'login');
    }

    $this->artisan('livedash:import-activity-log', ['--dry-run' => true])
        ->expectsOutputToContain('Would send 1001 events, up to row 1001.')
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('says so when there is nothing to send', function (): void {
    fakeLivedash();

    $this->artisan('livedash:import-activity-log')
        ->expectsOutputToContain('Sent 0 events.')
        ->assertSuccessful();
});

it('needs livedash to be on with a secret key', function (): void {
    config(['livedash.secret_key' => null]);

    $this->artisan('livedash:import-activity-log')
        ->expectsOutputToContain('Set LIVEDASH_SECRET_KEY')
        ->assertFailed();
});

it('tries a refused batch three times, then says where to resume', function (): void {
    Http::fake(['livedash.test/*' => Http::sequence()
        ->push(['accepted' => 1000], 202)
        ->push(status: 503)
        ->push(status: 503)
        ->push(status: 503)]);

    foreach (range(1, ImportActivityLog::BATCH + 1) as $index) {
        logRow('auth', 'login');
    }

    $this->artisan('livedash:import-activity-log')
        ->expectsOutputToContain('Run again with --after=1000.')
        ->assertFailed();

    Http::assertSentCount(4);
    Sleep::assertSequence([Sleep::for(0)->seconds(), Sleep::for(0)->seconds(), Sleep::for(5)->seconds(), Sleep::for(30)->seconds()]);
});

it('stops at the first batch livedash will not take', function (): void {
    Http::fake(['livedash.test/*' => Http::response(status: 422)]);

    foreach (range(1, ImportActivityLog::BATCH) as $index) {
        logRow('auth', 'login');
    }

    $this->artisan('livedash:import-activity-log', ['--after' => 0])
        ->expectsOutputToContain('Run again with --after=0.')
        ->assertFailed();
});
