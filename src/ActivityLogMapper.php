<?php

declare(strict_types=1);

namespace Mettr\Laravel;

use Carbon\CarbonImmutable;

/**
 * Turns a row of spatie/laravel-activitylog's activity_log into a mettr
 * event (spec, section 8c):
 *
 * - navigation/page_view and navigation/view -> pageview
 * - error/not_found and error/exception -> error "404" and "exception"
 * - auth/register -> event "signup", other auth/* -> event of that name
 * - anything else -> event "<log_name>.<description>", such as "post.view"
 *   (a page view of an entity, written beside the page_view of the visit)
 *
 * The request context in `properties` (ip, user_agent, url, referrer) fills
 * the event's fields; place and network keys are dropped, since mettr
 * places the address itself; the rest become props, after the subject's
 * type and id when the row has one. An exception keeps its class only, as
 * the SDK's own exception reporting sends it: the message may hold what the
 * app's users typed.
 *
 * @phpstan-type ActivityRow object{id: int|string, log_name: ?string, description: ?string, properties: ?string, causer_id: int|string|null, causer_type: ?string, subject_type?: ?string, subject_id?: int|string|null, created_at: string}
 */
final class ActivityLogMapper
{
    public const int MAX_PROPS = 30;

    public const int MAX_PROP_LENGTH = 500;

    private const array CONTEXT = ['ip', 'user_agent', 'url', 'referrer', 'asn', 'country', 'city', 'region', 'lat', 'lon'];

    private const array PAGE_VIEWS = ['page_view', 'view'];

    /** @var array<string, string|null> users' ids already found, as a history has many rows of each */
    private array $users = [];

    /**
     * @param  ActivityRow  $row
     * @return array<string, mixed>|null the event, or null for a row that is not one
     */
    public function map(object $row, string $timezone = 'UTC'): ?array
    {
        $log = $row->log_name ?? 'default';
        $description = (string) $row->description;
        /** @var mixed $decoded */
        $decoded = json_decode((string) $row->properties, true);
        $properties = is_array($decoded) ? $decoded : [];
        $subjectType = $row->subject_type ?? null;
        $subjectId = $row->subject_id ?? null;
        $subject = $subjectType === null || $subjectId === null ? [] : [
            'subject_type' => class_basename($subjectType),
            'subject_id' => (string) $subjectId,
        ];

        [$type, $name] = match (true) {
            $log === 'navigation' && in_array($description, self::PAGE_VIEWS, true) => ['pageview', null],
            $log === 'error' && $description === 'not_found' => ['error', '404'],
            $log === 'error' && $description === 'exception' => ['error', 'exception'],
            $log === 'auth' => ['event', $description === 'register' ? 'signup' : $description],
            default => ['event', $log.'.'.$description],
        };

        if ($name === '') {
            $name = $log;
        }

        $url = $this->string($properties, 'url');

        if ($type === 'pageview' && $url === null) {
            return null;
        }

        return array_filter([
            'type' => $type,
            'name' => $name === null ? null : mb_substr($name, 0, 100),
            'source_id' => 'activity_log:'.$row->id,
            'ts' => CarbonImmutable::parse($row->created_at, $timezone)->utc()->toIso8601ZuluString('microsecond'),
            'url' => $url,
            'referrer' => $this->string($properties, 'referrer'),
            'ip' => $this->ip($properties),
            'user_agent' => $this->string($properties, 'user_agent', 1000),
            'user_id' => $row->causer_type !== null && $row->causer_id !== null ? $this->user($row->causer_type, $row->causer_id) : null,
            'props' => $this->props($type === 'error' && $name === 'exception' ? array_intersect_key($properties, ['class' => true]) : $properties, $subject),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    private function user(string $type, int|string $id): ?string
    {
        $causer = $type.':'.$id;

        if (! array_key_exists($causer, $this->users)) {
            $this->users[$causer] = UserId::ofCauser($type, $id);
        }

        return $this->users[$causer];
    }

    /**
     * @param  array<array-key, mixed>  $properties
     */
    private function string(array $properties, string $key, int $max = 8000): ?string
    {
        $value = $properties[$key] ?? null;

        return is_string($value) && $value !== '' ? mb_substr($value, 0, $max) : null;
    }

    /**
     * @param  array<array-key, mixed>  $properties
     */
    private function ip(array $properties): ?string
    {
        $ip = $this->string($properties, 'ip');

        return $ip !== null && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    /**
     * Flat, scalar, named as mettr takes props, and no more than it takes;
     * nested values and the request context are left out.
     *
     * @param  array<array-key, mixed>  $properties
     * @param  array<string, string>  $props  what goes first (the subject)
     * @return array<string, scalar|null>
     */
    private function props(array $properties, array $props): array
    {
        foreach ($properties as $key => $value) {
            if (count($props) >= self::MAX_PROPS) {
                break;
            }

            if (! is_string($key) || array_key_exists($key, $props) || in_array($key, self::CONTEXT, true) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $key) !== 1) {
                continue;
            }

            if (is_string($value)) {
                $props[$key] = mb_substr($value, 0, self::MAX_PROP_LENGTH);
            } elseif (is_scalar($value) || $value === null) {
                $props[$key] = $value;
            }
        }

        return $props;
    }
}
