<?php

declare(strict_types=1);

namespace Mettr\Laravel;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Gate;

/**
 * Sends the product's own events as spatie/laravel-activitylog writes them
 * (`mettr.activity_log.live`), for an app that already logs its clicks,
 * downloads and likes there: the same mapping as the history import, so
 * live and imported events share their names and props.
 *
 * Only events: page views and errors are sent by the SDK itself (its
 * middleware and exception reporting), and so are sign-ins, so the auth
 * log is left out by default with the other logs in
 * `mettr.activity_log.skip`. A row caused by staff is not sent, even from a
 * queued job where nobody is signed in.
 */
final readonly class ActivityLogMirror
{
    public function __construct(private Client $client, private ActivityLogMapper $mapper) {}

    public function __invoke(Model $activity): void
    {
        if (config('mettr.activity_log.live') !== true || ! $this->client->enabled()) {
            return;
        }

        /** @var object{id: int|string, log_name: ?string, description: ?string, properties: ?string, causer_id: int|string|null, causer_type: ?string, subject_type?: ?string, subject_id?: int|string|null, created_at: string} $row */
        $row = (object) $activity->getRawOriginal();
        /** @var list<string> $skip */
        $skip = config('mettr.activity_log.skip', []);

        if (in_array($row->log_name, $skip, true)) {
            return;
        }

        /** @var string $timezone */
        $timezone = config('app.timezone', 'UTC');
        $event = $this->mapper->map($row, $timezone);

        if ($event === null || $event['type'] !== 'event' || $this->causedByStaff($row)) {
            return;
        }

        /** @var string|null $userId */
        $userId = $event['user_id'] ?? null;
        unset($event['source_id'], $event['user_id']);

        $this->client->record($event, $userId);
    }

    /**
     * @param  object{causer_id: int|string|null, causer_type: ?string}  $row
     */
    private function causedByStaff(object $row): bool
    {
        $gate = config('mettr.staff_gate');

        if (! is_string($gate) || $gate === '' || $row->causer_type === null || $row->causer_id === null) {
            return false;
        }

        $class = Relation::getMorphedModel($row->causer_type) ?? $row->causer_type;

        if (! is_a($class, Model::class, true)) {
            return false;
        }

        $causer = $class::query()->find($row->causer_id);

        return $causer instanceof Authenticatable && Gate::forUser($causer)->allows($gate);
    }
}
