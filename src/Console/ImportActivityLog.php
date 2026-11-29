<?php

declare(strict_types=1);

namespace Mettr\Laravel\Console;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Mettr\Laravel\ActivityLogMapper;
use Mettr\Laravel\Client;

/**
 * Sends the history in activity_log to mettr (POST /api/v1/import), in
 * id order, a thousand events at a time. Each event carries its row id, so
 * running it again adds nothing twice; --after resumes where a run stopped.
 *
 * Left out by default: response_times, edge_cache and indexing, logs that
 * hold the server's own snapshots, not visits.
 *
 * @phpstan-import-type ActivityRow from ActivityLogMapper
 */
final class ImportActivityLog extends Command
{
    public const int BATCH = 1000;

    /** Seconds to wait before each try of a batch. */
    public const array WAITS = [0, 5, 30];

    /** Seconds mettr has to take a batch: a thousand rows are enriched as they arrive. */
    public const int TIMEOUT = 60;

    protected $signature = 'mettr:import-activity-log
        {--table=activity_log : The activity log table}
        {--connection= : The database connection, if not the default}
        {--after=0 : Start after this row id (to resume)}
        {--before= : Only rows created before this time, in --timezone (when the site started sending live)}
        {--skip-log=response_times,edge_cache,indexing : Log names to leave out, comma separated}
        {--skip-causer= : User ids to leave out (staff), comma separated}
        {--timezone= : The zone created_at was written in (default: app.timezone)}
        {--dry-run : Count what would be sent, and send nothing}';

    protected $description = 'Import the activity_log history into mettr';

    private int|string $resumeAfter = 0;

    public function handle(ActivityLogMapper $mapper, Client $client): int
    {
        $dryRun = $this->option('dry-run') === true;

        if (! $dryRun && ! $client->enabled()) {
            $this->components->error('Set METTR_SECRET_KEY and enable mettr first.');

            return self::FAILURE;
        }

        $configured = $this->stringOption('timezone') ?? config('app.timezone');
        $timezone = is_string($configured) ? $configured : 'UTC';

        try {
            $before = $this->before($timezone);
        } catch (InvalidFormatException) {
            $this->components->error('--before is not a time: give it as 2026-11-29 20:48.');

            return self::FAILURE;
        }

        $this->resumeAfter = (int) $this->option('after');
        $sent = 0;
        $batch = [];
        $lastId = null;

        foreach ($this->rows($before)->lazyById(self::BATCH) as $row) {
            /** @var ActivityRow $row */
            $event = $mapper->map($row, $timezone);
            $lastId = $row->id;

            if ($event !== null) {
                $batch[] = $event;
            }

            if (count($batch) === self::BATCH) {
                if (! $dryRun && ! $this->deliver($client, $batch, $lastId)) {
                    return self::FAILURE;
                }

                $sent += count($batch);
                $batch = [];
            }
        }

        if ($batch !== [] && ! $dryRun && ! $this->deliver($client, $batch, $lastId)) {
            return self::FAILURE;
        }

        $sent += count($batch);

        $this->components->info(sprintf(
            '%s %d events%s.',
            $dryRun ? 'Would send' : 'Sent',
            $sent,
            $lastId === null ? '' : ', up to row '.$lastId,
        ));

        return self::SUCCESS;
    }

    /**
     * --before as created_at holds it: a wall-clock time in the log's zone.
     */
    private function before(string $timezone): ?string
    {
        $before = $this->stringOption('before');

        return $before === null ? null : Date::parse($before, $timezone)->format('Y-m-d H:i:s');
    }

    private function rows(?string $before): Builder
    {
        $skipLogs = $this->listOption('skip-log');
        $skipCausers = $this->listOption('skip-causer');

        return DB::connection($this->stringOption('connection'))
            ->table($this->stringOption('table') ?? 'activity_log')
            ->where('id', '>', (int) $this->option('after'))
            ->when($before !== null, static fn (Builder $query) => $query->where('created_at', '<', $before))
            ->when($skipLogs !== [], static fn (Builder $query) => $query->where(
                static fn (Builder $query) => $query->whereNull('log_name')->orWhereNotIn('log_name', $skipLogs),
            ))
            ->when($skipCausers !== [], static fn (Builder $query) => $query->where(
                static fn (Builder $query) => $query->whereNull('causer_id')->orWhereNotIn('causer_id', $skipCausers),
            ));
    }

    /**
     * @param  list<array<string, mixed>>  $batch
     */
    private function deliver(Client $client, array $batch, int|string $lastId): bool
    {
        foreach (self::WAITS as $wait) {
            Sleep::sleep($wait);

            if ($client->send($batch, '/api/v1/import', self::TIMEOUT)) {
                $this->components->twoColumnDetail('Sent up to row', (string) $lastId);
                $this->resumeAfter = $lastId;

                return true;
            }
        }

        $this->components->error(sprintf(
            'mettr did not take the batch after row %s (the reason is in the log). Run again with --after=%s.',
            $this->resumeAfter,
            $this->resumeAfter,
        ));

        return false;
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function listOption(string $name): array
    {
        return array_values(array_filter(
            array_map(trim(...), explode(',', $this->stringOption($name) ?? '')),
            static fn (string $value): bool => $value !== '',
        ));
    }
}
