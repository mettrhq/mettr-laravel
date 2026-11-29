<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Mettr\Laravel\Console\ImportActivityLog;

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
function logRow(?string $log, string $description, array $properties = [], ?int $causer = null, string $at = '2026-03-01 12:00:00'): void
{
    DB::table('activity_log')->insert([
        'log_name' => $log,
        'description' => $description,
        'causer_type' => $causer === null ? null : 'App\\Models\\User',
        'causer_id' => $causer,
        'properties' => json_encode($properties),
        'created_at' => $at,
    ]);
}

it('gives mettr longer than a live batch to take a thousand rows', function (): void {
    $timeouts = [];
    Http::fake(function (HttpRequest $request, array $options) use (&$timeouts) {
        $timeouts[] = $options['timeout'];

        return Http::response(['accepted' => 1], 202);
    });
    logRow('auth', 'login');

    $this->artisan('mettr:import-activity-log')->assertSuccessful();

    expect($timeouts)->toBe([ImportActivityLog::TIMEOUT]);
});

it('stops before the time the site started sending live', function (): void {
    fakeMettr();
    logRow('auth', 'login', at: '2026-03-01 12:00:00');
    logRow('auth', 'logout', at: '2026-03-01 12:29:59');
    logRow('auth', 'login', at: '2026-03-01 12:30:00');

    $this->artisan('mettr:import-activity-log', ['--before' => '2026-03-01 12:30'])
        ->expectsOutputToContain('Sent 2 events, up to row 2.')
        ->assertSuccessful();

    expect(array_column(sentEvents(), 'source_id'))->toBe(['activity_log:1', 'activity_log:2']);
});

it('refuses a --before that is not a time', function (): void {
    fakeMettr();
    logRow('auth', 'login');

    $this->artisan('mettr:import-activity-log', ['--before' => 'when the site went live'])
        ->expectsOutputToContain('--before is not a time')
        ->assertFailed();

    Http::assertNothingSent();
});

it('sends the history to the import endpoint, leaving out what it was told to', function (): void {
    fakeMettr();
    logRow('navigation', 'page_view', ['url' => 'https://shop.test/'], 3);
    logRow('response_times', 'request', ['ms' => 40]);
    logRow('navigation', 'page_view', ['url' => 'https://shop.test/admin'], 1);
    logRow(null, 'created');
    logRow('auth', 'login', causer: 3);
    logRow('navigation', 'page_view');
    logRow('edge_cache', 'cache_snapshot', ['hits' => 9]);

    $this->artisan('mettr:import-activity-log', ['--skip-causer' => '1, 2'])
        ->expectsOutputToContain('Sent 3 events, up to row 6.')
        ->assertSuccessful();

    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://mettr.test/api/v1/import');
    expect(array_column(sentEvents(), 'source_id'))->toBe(['activity_log:1', 'activity_log:4', 'activity_log:5']);
});

it('resumes after a row, in another zone and from another table and connection', function (): void {
    fakeMettr();
    logRow('auth', 'login');
    logRow('auth', 'logout');

    $this->artisan('mettr:import-activity-log', [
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
    fakeMettr();

    foreach (range(1, ImportActivityLog::BATCH + 1) as $index) {
        logRow('auth', 'login');
    }

    $this->artisan('mettr:import-activity-log')
        ->expectsOutputToContain('Sent 1001 events, up to row 1001.')
        ->assertSuccessful();

    Http::assertSentCount(2);
});

it('counts without sending on a dry run, even while off', function (): void {
    Http::fake();
    config(['mettr.enabled' => false]);

    foreach (range(1, ImportActivityLog::BATCH + 1) as $index) {
        logRow('auth', 'login');
    }

    $this->artisan('mettr:import-activity-log', ['--dry-run' => true])
        ->expectsOutputToContain('Would send 1001 events, up to row 1001.')
        ->assertSuccessful();

    Http::assertNothingSent();
});

it('says so when there is nothing to send', function (): void {
    fakeMettr();

    $this->artisan('mettr:import-activity-log')
        ->expectsOutputToContain('Sent 0 events.')
        ->assertSuccessful();
});

it('needs mettr to be on with a secret key', function (): void {
    config(['mettr.secret_key' => null]);

    $this->artisan('mettr:import-activity-log')
        ->expectsOutputToContain('Set METTR_SECRET_KEY')
        ->assertFailed();
});

it('tries a refused batch three times, then says where to resume', function (): void {
    Http::fake(['mettr.test/*' => Http::sequence()
        ->push(['accepted' => 1000], 202)
        ->push(status: 503)
        ->push(status: 503)
        ->push(status: 503)]);

    foreach (range(1, ImportActivityLog::BATCH + 1) as $index) {
        logRow('auth', 'login');
    }

    $this->artisan('mettr:import-activity-log')
        ->expectsOutputToContain('Run again with --after=1000.')
        ->assertFailed();

    Http::assertSentCount(4);
    Sleep::assertSequence([Sleep::for(0)->seconds(), Sleep::for(0)->seconds(), Sleep::for(5)->seconds(), Sleep::for(30)->seconds()]);
});

it('stops at the first batch mettr will not take', function (): void {
    Http::fake(['mettr.test/*' => Http::response(status: 422)]);

    foreach (range(1, ImportActivityLog::BATCH) as $index) {
        logRow('auth', 'login');
    }

    $this->artisan('mettr:import-activity-log', ['--after' => 0])
        ->expectsOutputToContain('Run again with --after=0.')
        ->assertFailed();
});
