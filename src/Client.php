<?php

declare(strict_types=1);

namespace Mettr\Laravel;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mettr\Laravel\Jobs\SendEvents;
use Throwable;

/**
 * Collects a request's events and sends them in one batch once the response
 * has gone, so the visitor never waits on mettr; or hands them to a
 * queue. Sending never throws into the app: a failure is logged, without
 * the payload.
 *
 * Each event carries the visitor's address, browser and signed-in user, as
 * the request saw them; mettr uses the address for the place and the
 * visitor hash and keeps nothing of it.
 */
final class Client
{
    public const int MAX_BATCH = 100;

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    private bool $flushScheduled = false;

    public function __construct(private readonly Application $app) {}

    /**
     * A custom event: Mettr::event('signup', ['plan' => 'pro']).
     *
     * @param  array<string, scalar|null>  $props
     */
    public function event(string $name, array $props = [], ?string $userId = null): void
    {
        $this->record(['type' => 'event', 'name' => $name, 'props' => $props], $userId);
    }

    /**
     * An error: a 404 or an exception.
     *
     * @param  array<string, scalar|null>  $props
     */
    public function error(string $name, array $props = []): void
    {
        $this->record(['type' => 'error', 'name' => $name, 'props' => $props]);
    }

    /**
     * A crawler's request: the page and the status it got. mettr names the
     * crawler from the user agent and checks it against its network.
     */
    public function crawl(int $status): void
    {
        $this->record(['type' => 'crawl', 'props' => ['status' => $status]]);
    }

    /**
     * Add an event with what the current request knows of the visitor.
     *
     * @param  array<string, mixed>  $event
     */
    public function record(array $event, ?string $userId = null): void
    {
        if (! $this->enabled() || $this->isStaff()) {
            return;
        }

        $request = $this->request();
        $userId ??= $this->userId();

        $this->buffer[] = array_filter([
            ...$event,
            // An event that says its own address keeps it, even none (a
            // heartbeat's goodbye); otherwise the request's.
            'url' => array_key_exists('url', $event) ? $event['url'] : $request?->fullUrl(),
            'ip' => $event['ip'] ?? ($request instanceof Request ? VisitorIp::of($request) : null),
            'user_agent' => $event['user_agent'] ?? $request?->userAgent(),
            // A crawl is nobody's (mettr refuses one with a user).
            'user_id' => ($event['type'] ?? null) === 'crawl' ? null : $userId,
            'props' => ($event['props'] ?? []) === [] ? null : $event['props'],
        ], static fn (mixed $value): bool => $value !== null);

        $this->scheduleFlush();
    }

    /**
     * Send what has been collected. Called after the response, at the end of
     * a console command or job, or by hand.
     */
    public function flush(): void
    {
        $events = $this->buffer;
        $this->buffer = [];

        foreach (array_chunk($events, self::MAX_BATCH) as $batch) {
            /** @var string|null $queue */
            $queue = config('mettr.queue');

            $queue === null
                ? $this->send($batch)
                : dispatch(new SendEvents($batch))->onConnection($queue);
        }
    }

    /**
     * POST a batch to mettr with the secret key, waiting the configured
     * seconds unless told otherwise (an import's big batches take longer).
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function send(array $events, string $path = '/api/v1/events', ?int $timeout = null): bool
    {
        /** @var string|null $secret */
        $secret = config('mettr.secret_key');

        if ($events === [] || $secret === null || $secret === '') {
            return false;
        }

        try {
            /** @var int $configured */
            $configured = config('mettr.timeout');
            $timeout ??= $configured;
            /** @var string $endpoint */
            $endpoint = config('mettr.endpoint');

            $response = Http::withToken($secret)
                ->acceptJson()
                ->timeout($timeout)
                ->post($endpoint.$path, ['events' => $events]);

            if ($response->successful()) {
                return true;
            }

            Log::warning('mettr refused a batch', ['status' => $response->status(), 'message' => $response->json('message')]);
        } catch (Throwable $exception) {
            Log::warning('mettr could not be reached', ['error' => $exception::class]);
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pending(): array
    {
        return $this->buffer;
    }

    public function enabled(): bool
    {
        $secret = config('mettr.secret_key');

        return config('mettr.enabled') === true && is_string($secret) && $secret !== '';
    }

    /**
     * Whether the signed-in user is staff by the configured gate.
     */
    public function isStaff(): bool
    {
        /** @var string|null $gate */
        $gate = config('mettr.staff_gate');

        return $gate !== null && $gate !== '' && $this->userId() !== null && Gate::allows($gate);
    }

    public function userId(): ?string
    {
        try {
            $user = $this->app->make('auth')->user();
        } catch (Throwable) {
            return null;
        }

        if (! $user instanceof Authenticatable) {
            return null;
        }

        $id = $user->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : null;
    }

    private function request(): ?Request
    {
        if (! $this->app->bound('request') || $this->app->runningInConsole() && ! $this->app->runningUnitTests()) {
            return null;
        }

        $request = $this->app->make('request');

        return $request instanceof Request ? $request : null;
    }

    private function scheduleFlush(): void
    {
        if ($this->flushScheduled) {
            return;
        }

        $this->flushScheduled = true;

        // After the response (or at the end of a command), whichever comes.
        $this->app->terminating(function (): void {
            $this->flushScheduled = false;
            $this->flush();
        });
    }
}
