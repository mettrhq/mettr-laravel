<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Mettr\Laravel\Client;

/**
 * A row as spatie/laravel-activitylog writes it, and the event it fires.
 */
final class MirroredActivity extends Model
{
    public $timestamps = false;

    protected $table = 'activity_log';

    protected $guarded = [];
}

/**
 * @property bool $admin
 */
final class MirroredUser extends User
{
    public $timestamps = false;

    /** @var array<string, string> */
    protected $casts = ['admin' => 'boolean'];

    protected $table = 'users';

    protected $guarded = [];
}

beforeEach(function (): void {
    config()->set('mettr.activity_log.live', true);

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

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->boolean('admin')->default(false);
    });
});

/**
 * @param  array<string, mixed>  $properties
 */
function written(?string $log, string $description, array $properties = [], ?string $causerType = null, ?int $causerId = null): void
{
    $row = MirroredActivity::query()->create([
        'log_name' => $log,
        'description' => $description,
        'subject_type' => 'App\\Models\\Image',
        'subject_id' => 27510,
        'causer_type' => $causerType,
        'causer_id' => $causerId,
        'properties' => json_encode($properties),
        'created_at' => '2026-11-29 21:44:25',
    ]);

    event('eloquent.created: Spatie\\Activitylog\\Models\\Activity', $row);
}

it('sends the product\'s own events as they are written, named as the import names them', function (): void {
    written('ui', 'quick_view', ['url' => 'https://wally.test/latest', 'ip' => '203.0.113.9', 'user_agent' => 'Mozilla/5.0', 'country' => 'GB'], MirroredUser::class, 7);

    expect(resolve(Client::class)->pending())->toBe([[
        'type' => 'event',
        'name' => 'ui.quick_view',
        'ts' => '2026-11-29T21:44:25.000000Z',
        'url' => 'https://wally.test/latest',
        'ip' => '203.0.113.9',
        'user_agent' => 'Mozilla/5.0',
        'props' => ['subject_type' => 'Image', 'subject_id' => '27510'],
        'user_id' => '7',
    ]]);
});

it('leaves out what the SDK sends itself and the skipped logs', function (): void {
    written('navigation', 'page_view', ['url' => 'https://wally.test/']);
    written('error', 'not_found', ['url' => 'https://wally.test/gone']);
    written('auth', 'login');
    written('response_times', 'hour_snapshot');

    expect(resolve(Client::class)->pending())->toBe([]);
});

it('sends nothing unless asked to, or while off', function (string $setting): void {
    config()->set($setting, false);

    written('engagement', 'download');

    expect(resolve(Client::class)->pending())->toBe([]);
})->with(['mettr.activity_log.live', 'mettr.enabled']);

it('leaves out what staff did, even from a job with nobody signed in', function (): void {
    config()->set('mettr.staff_gate', 'mettr-staff');
    Gate::define('mettr-staff', static fn (MirroredUser $user): bool => $user->admin);
    MirroredUser::query()->create(['id' => 1, 'admin' => true]);
    MirroredUser::query()->create(['id' => 2, 'admin' => false]);
    Relation::morphMap(['user' => MirroredUser::class]);

    written('engagement', 'like', causerType: 'user', causerId: 1);
    written('engagement', 'like', causerType: MirroredUser::class, causerId: 1);
    written('engagement', 'like', causerType: 'user', causerId: 2);
    // A causer that is not a model, or is gone, is nobody's staff.
    written('engagement', 'save', causerType: 'App\\Nothing', causerId: 3);
    written('engagement', 'save', causerType: 'user', causerId: 99);
    written('engagement', 'download');

    expect(array_column(resolve(Client::class)->pending(), 'user_id'))->toBe(['2', '3', '99'])
        ->and(resolve(Client::class)->pending())->toHaveCount(4);

    Relation::morphMap([], false);
});
