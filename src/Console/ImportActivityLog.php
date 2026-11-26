<?php

declare(strict_types=1);

namespace Livedash\Laravel\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Livedash\Laravel\ActivityLogMapper;
use Livedash\Laravel\Client;

/**
 * Sends the history in activity_log to livedash (POST /api/v1/import), in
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

    protected $signature = 'livedash:import-activity-log
        {--table=activity_log : The activity log table}
        {--connection= : The database connection, if not the default}
        {--after=0 : Start after this row id (to resume)}
        {--skip-log=response_times,edge_cache,indexing : Log names to leave out, comma separated}
        {--skip-causer= : User ids to leave out (staff), comma separated}
        {--timezone= : The zone created_at was written in (default: app.timezone)}
        {--dry-run : Count what would be sent, and send nothing}';

    protected $description = 'Import the activity_log history into livedash';

    private int|string $resumeAfter = 0;

    public function handle(ActivityLogMapper $mapper, Client $client): int
    {
        $dryRun = $this->option('dry-run') === true;

        if (! $dryRun && ! $client->enabled()) {
            $this->components->error('Set LIVEDASH_SECRET_KEY and enable livedash first.');

            return self::FAILURE;
        }

        $timezone = $this->stringOption('timezone') ?? config('app.timezone');
        $this->resumeAfter = (int) $this->option('after');
        $sent = 0;
        $batch = [];
        $lastId = null;

        foreach ($this->rows()->lazyById(self::BATCH) as $row) {
            /** @var ActivityRow $row */
            $event = $mapper->map($row, is_string($timezone) ? $timezone : 'UTC');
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

    private function rows(): Builder
    {
        $skipLogs = $this->listOption('skip-log');
        $skipCausers = $this->listOption('skip-causer');

        return DB::connection($this->stringOption('connection'))
            ->table($this->stringOption('table') ?? 'activity_log')
            ->where('id', '>', (int) $this->option('after'))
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

            if ($client->send($batch, '/api/v1/import')) {
                $this->components->twoColumnDetail('Sent up to row', (string) $lastId);
                $this->resumeAfter = $lastId;

                return true;
            }
        }

        $this->components->error(sprintf(
            'livedash did not take the batch after row %s (the reason is in the log). Run again with --after=%s.',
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
