<?php

declare(strict_types=1);

namespace Mettr\Laravel;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mettr\Laravel\Jobs\SendEvents;
use Mettr\Laravel\Jobs\SendSubscriptions;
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

    /** The longest referrer mettr takes (EventPayload): a longer one is left out. */
    public const int MAX_REFERRER = 8000;

    /** @var list<array<string, mixed>> */
    private array $buffer = [];

    /** @var list<array<string, mixed>> */
    private array $subscriptions = [];

    private bool $flushScheduled = false;

    public function __construct(private readonly Application $app) {}

    /**
     * A custom event: Mettr::event('signup', ['plan' => 'pro']). Its page is
     * the one given, else the request's (see page()).
     *
     * @param  array<string, scalar|null>  $props
     */
    public function event(string $name, array $props = [], ?string $userId = null, ?string $url = null): void
    {
        $this->record(['type' => 'event', 'name' => $name, 'props' => $props, ...($url === null ? [] : ['url' => $url])], $userId);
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
     * A call to the app's own MCP server (Http\Middleware\TrackMcp): with
     * the signed-in user, never the request's address, user agent or page,
     * which are the AI assistant's, not the person's.
     *
     * @param  array<string, scalar|null>  $props
     */
    public function mcp(string $name, array $props): void
    {
        $this->record(['type' => 'event', 'name' => $name, 'url' => null, 'ip' => null, 'user_agent' => null, 'props' => $props]);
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
     * A subscription of the app's own billing, as it is now, for MRR when
     * mettr does not read the billing itself (not Stripe or Paddle). Send
     * it whenever it changes, and every subscription once for the history.
     * It goes with the events, after the response or through the queue.
     *
     * - $status: active or past_due (both pay), trialing, paused, canceled.
     * - $amount: what it bills each cycle before tax, in the currency's
     *   main unit (19.00); every $intervalCount $interval (day, week,
     *   month, year).
     * - $changedAt: when it became as sent (now if null); $canceledAt:
     *   when it stopped paying; $startedAt: when it first paid.
     */
    public function subscription(
        string $id,
        string $status,
        int|float $amount,
        string $currency,
        string $interval = 'month',
        int $intervalCount = 1,
        ?string $userId = null,
        ?string $plan = null,
        ?DateTimeInterface $startedAt = null,
        ?DateTimeInterface $canceledAt = null,
        ?DateTimeInterface $changedAt = null,
    ): void {
        $this->subscriptions([array_filter([
            'id' => $id,
            'status' => $status,
            'amount' => $amount,
            'currency' => $currency,
            'interval' => $interval,
            'interval_count' => $intervalCount,
            'user_id' => $userId,
            'plan' => $plan,
            'started_at' => $this->moment($startedAt),
            'canceled_at' => $this->moment($canceledAt),
            'changed_at' => $this->moment($changedAt),
        ], static fn (mixed $value): bool => $value !== null)]);
    }

    /**
     * Subscriptions as mettr takes them (POST /api/v1/subscriptions).
     *
     * @param  list<array<string, mixed>>  $subscriptions
     */
    public function subscriptions(array $subscriptions): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->subscriptions = [...$this->subscriptions, ...$subscriptions];

        $this->scheduleFlush();
    }

    /**
     * Add an event with what the current request knows of the visitor.
     * Nothing is added during a request mettr.ignore names: not its 404 or
     * timing, nor a sign-in, an exception or the app's own event it causes.
     *
     * @param  array<string, mixed>  $event
     */
    public function record(array $event, ?string $userId = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        $request = $this->request();

        if ($request instanceof Request && self::ignores($request) || $this->isStaff()) {
            return;
        }

        $userId ??= $this->userId();

        $this->buffer[] = array_filter([
            ...$event,
            // An event that says its own address, visitor address or user
            // agent keeps it, even none (a heartbeat's goodbye, an MCP
            // call); otherwise the request's.
            'url' => array_key_exists('url', $event) ? $event['url'] : $this->page($event, $request),
            'ip' => array_key_exists('ip', $event) ? $event['ip'] : ($request instanceof Request ? VisitorIp::of($request) : null),
            'user_agent' => array_key_exists('user_agent', $event) ? $event['user_agent'] : $request?->userAgent(),
            'referrer' => array_key_exists('referrer', $event) ? $event['referrer'] : $this->referrer($event, $request),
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
        $subscriptions = $this->subscriptions;
        $this->buffer = [];
        $this->subscriptions = [];
        /** @var string|null $queue */
        $queue = config('mettr.queue');

        foreach (array_chunk($events, self::MAX_BATCH) as $batch) {
            $queue === null
                ? $this->send($batch)
                : dispatch(new SendEvents($batch))->onConnection($queue);
        }

        foreach (array_chunk($subscriptions, self::MAX_BATCH) as $batch) {
            $queue === null
                ? $this->sendSubscriptions($batch)
                : dispatch(new SendSubscriptions($batch))->onConnection($queue);
        }
    }

    /**
     * POST a batch of subscriptions to mettr. False too when the site's
     * revenue comes from Stripe or Paddle (mettr reads those itself).
     *
     * @param  list<array<string, mixed>>  $subscriptions
     */
    public function sendSubscriptions(array $subscriptions): bool
    {
        return $this->send($subscriptions, '/api/v1/subscriptions', key: 'subscriptions');
    }

    /**
     * POST a batch to mettr with the secret key, waiting the configured
     * seconds unless told otherwise (an import's big batches take longer).
     *
     * @param  list<array<string, mixed>>  $events
     */
    public function send(array $events, string $path = '/api/v1/events', ?int $timeout = null, string $key = 'events'): bool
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
                ->post($endpoint.$path, [$key => $events]);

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
     * Whether a request is one mettr.ignore names (as Request::is() reads
     * them): nothing it causes is sent. Subscriptions still are: they are
     * the billing's state, not traffic.
     */
    public static function ignores(Request $request): bool
    {
        /** @var list<string> $ignore */
        $ignore = config('mettr.ignore', []);

        return $ignore !== [] && $request->is(...$ignore);
    }

    /**
     * Whether the signed-in user is staff by the configured gate.
     */
    public function isStaff(): bool
    {
        /** @var string|null $gate */
        $gate = config('mettr.staff_gate');

        return $gate !== null && $gate !== '' && $this->user() instanceof Authenticatable && Gate::allows($gate);
    }

    /**
     * The signature of a signed-in user's id, for the browser script
     * (data-user-sig, or identify() after a sign-in without a reload):
     * HMAC-SHA256 of the id, keyed with the SHA-256 of the secret key.
     * mettr takes a user id from a browser only with it. Null without a
     * secret key.
     */
    public function userSignature(string $userId): ?string
    {
        $secret = config('mettr.secret_key');

        return is_string($secret) && $secret !== '' ? hash_hmac('sha256', $userId, hash('sha256', $secret)) : null;
    }

    /**
     * The signed-in user's id, as mettr knows them (UserId).
     */
    public function userId(): ?string
    {
        $user = $this->user();

        return $user instanceof Authenticatable ? UserId::of($user) : null;
    }

    private function user(): ?Authenticatable
    {
        try {
            $user = $this->app->make('auth')->user();
        } catch (Throwable) {
            return null;
        }

        return $user instanceof Authenticatable ? $user : null;
    }

    /**
     * A moment in UTC, as mettr reads them.
     */
    private function moment(?DateTimeInterface $moment): ?string
    {
        return $moment instanceof DateTimeInterface ? CarbonImmutable::instance($moment)->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }

    /**
     * The page an event happened on. A request that is not a GET (a
     * Livewire action on /livewire/update, a form, a page's own fetch) is
     * made by a page of the site, which its Referer names: that page, when
     * the Referer is this host's. Anything else, and any other event, is
     * the request's own address. mettr strips secrets from either.
     *
     * @param  array<string, mixed>  $event
     */
    private function page(array $event, ?Request $request): ?string
    {
        if (! $request instanceof Request) {
            return null;
        }

        $referer = $request->headers->get('referer');

        if (($event['type'] ?? null) === 'event'
            && ! $request->isMethodSafe()
            && is_string($referer)
            && mb_strlen($referer) <= self::MAX_REFERRER
            && mb_strtolower((string) parse_url($referer, PHP_URL_HOST)) === mb_strtolower($request->getHost())) {
            return $referer;
        }

        return $request->fullUrl();
    }

    /**
     * The page an error's visitor came from (the Referer header), so mettr
     * tells a broken link on the site from a scanner's guess, which comes
     * with none. Only errors carry it; mettr strips its secrets before it
     * keeps it.
     *
     * @param  array<string, mixed>  $event
     */
    private function referrer(array $event, ?Request $request): ?string
    {
        if (($event['type'] ?? null) !== 'error' || ! $request instanceof Request) {
            return null;
        }

        $referrer = $request->headers->get('referer');

        return $referrer === null || $referrer === '' || mb_strlen($referrer) > self::MAX_REFERRER ? null : $referrer;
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
