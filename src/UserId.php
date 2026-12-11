<?php

declare(strict_types=1);

namespace Mettr\Laravel;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The id mettr knows a user by: the one Laravel signs them in with, or the
 * attribute `mettr.user_key` names (a uid, a ulid), for an app whose own ids
 * are a count it would rather not show: without the proxy the id is in the
 * page. A user with nothing under that attribute has no id, never the
 * other one in its place.
 */
final class UserId
{
    public static function of(Authenticatable $user): ?string
    {
        $key = self::key();

        return self::text($key === null ? $user->getAuthIdentifier() : data_get($user, $key));
    }

    /**
     * The same for a row of the activity log, which holds its causer by the
     * model's key: looked up when another attribute is asked for.
     */
    public static function ofCauser(string $type, int|string $id): ?string
    {
        $key = self::key();

        return $key === null ? (string) $id : self::text(data_get(self::causer($type, $id), $key));
    }

    /**
     * The model that caused a row of the activity log; null when it is gone.
     */
    public static function causer(string $type, int|string $id): ?Model
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        return is_a($class, Model::class, true) ? $class::query()->find($id) : null;
    }

    private static function key(): ?string
    {
        $key = config('mettr.user_key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    private static function text(mixed $id): ?string
    {
        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }
}
