<?php

declare(strict_types=1);

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Mettr\Laravel\ActivityLogMapper;
use Mettr\Laravel\Client;
use Mettr\Laravel\MettrServiceProvider;
use Mettr\Laravel\UserId;

final class UidUser extends User
{
    public $timestamps = false;

    protected $table = 'users';

    protected $guarded = [];
}

beforeEach(function (): void {
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('uid')->nullable();
    });
});

it('is the id Laravel signs in with, unless another attribute is named', function (mixed $key, ?string $id): void {
    config(['mettr.user_key' => $key]);

    expect(UserId::of(new GenericUser(['id' => 7, 'uid' => 'k3v9'])))->toBe($id)
        ->and(UserId::of(UidUser::query()->create(['id' => 7, 'uid' => 'k3v9'])))->toBe($id);
})->with([
    'none' => [null, '7'],
    'empty' => ['', '7'],
    'another' => ['uid', 'k3v9'],
    'one they have not' => ['ulid', null],
]);

it('never falls back to the other id for a user with nothing under the key', function (): void {
    config(['mettr.user_key' => 'uid', 'mettr.proxy_path' => null]);
    $this->actingAs(UidUser::query()->create(['uid' => null]));

    expect(resolve(Client::class)->userId())->toBeNull()
        ->and(MettrServiceProvider::scriptTag())->not->toContain('data-user');

    $this->actingAs(UidUser::query()->create(['uid' => '']));
    expect(resolve(Client::class)->userId())->toBeNull();
});

it('names the user by it on the tag, at sign-in and at sign-up', function (): void {
    config(['mettr.user_key' => 'uid', 'mettr.proxy_path' => null]);
    $user = UidUser::query()->create(['uid' => 'k3v9']);
    $this->actingAs($user);
    $client = resolve(Client::class);

    expect(MettrServiceProvider::scriptTag())
        ->toContain('data-user="k3v9" data-user-sig="'.$client->userSignature('k3v9').'"');

    event(new Login('web', $user, false));
    event(new Registered($user));

    expect(array_column($client->pending(), 'user_id'))->toBe(['k3v9', 'k3v9']);
});

it('still knows staff who have nothing under the key', function (): void {
    Gate::define('staff', static fn (): bool => true);
    config(['mettr.user_key' => 'uid', 'mettr.staff_gate' => 'staff']);
    $this->actingAs(UidUser::query()->create(['uid' => null]));

    expect(resolve(Client::class)->isStaff())->toBeTrue();
});

it('finds the causer of an activity log row, once for all of their rows', function (): void {
    config(['mettr.user_key' => 'uid']);
    Relation::morphMap(['user' => UidUser::class]);
    $user = UidUser::query()->create(['uid' => 'k3v9']);
    $row = static fn (string $type, int $id): object => (object) [
        'id' => 1, 'log_name' => 'ui', 'description' => 'like', 'properties' => null,
        'causer_id' => $id, 'causer_type' => $type, 'subject_type' => null, 'subject_id' => null,
        'created_at' => '2026-03-01 12:00:00',
    ];
    $mapper = new ActivityLogMapper;
    DB::enableQueryLog();

    expect($mapper->map($row('user', (int) $user->getKey()))['user_id'] ?? null)->toBe('k3v9')
        ->and($mapper->map($row('user', (int) $user->getKey()))['user_id'] ?? null)->toBe('k3v9')
        ->and(DB::getQueryLog())->toHaveCount(1)
        // Gone since, or no model at all: nobody.
        ->and($mapper->map($row('user', 999)))->not->toHaveKey('user_id')
        ->and($mapper->map($row('App\\Robot', 1)))->not->toHaveKey('user_id');

    Relation::morphMap([], false);
});
