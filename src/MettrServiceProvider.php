<?php

declare(strict_types=1);

namespace Mettr\Laravel;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Mettr\Laravel\Console\ImportActivityLog;
use Mettr\Laravel\Exceptions\DeliveryFailed;
use Mettr\Laravel\Http\Controllers\EventsController;
use Mettr\Laravel\Http\Controllers\ScriptController;
use Mettr\Laravel\Http\Middleware\TrackMcp;
use Mettr\Laravel\Http\Middleware\TrackRequests;
use Mettr\Laravel\Jobs\SendEvents;
use Throwable;

final class MettrServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/mettr.php', 'mettr');
        $this->app->singleton(Client::class);
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/mettr.php' => config_path('mettr.php')], 'mettr-config');
        $this->commands([ImportActivityLog::class]);

        $this->registerRoutes();
        // For the route of the app's own MCP server.
        Route::aliasMiddleware('mettr.mcp', TrackMcp::class);
        Blade::directive('mettr', static fn (): string => '<?php echo \\'.self::class.'::scriptTag(); ?>');
        // "Analytics by mettr" for a footer: @mettrBadge, @mettrBadge('outline').
        Blade::directive('mettrBadge', static fn (string $name): string => '<?php echo \\'.Badge::class.'::html('.$name.'); ?>');
        $this->registerListeners();
        $this->registerExceptionReporting();

        // Global, not in the web group: a URL no route matches (what scanners
        // probe) never reaches a group's middleware.
        $kernel = $this->app->make(KernelContract::class);

        if ($kernel instanceof Kernel) {
            $kernel->pushMiddleware(TrackRequests::class);
        }
    }

    /**
     * The first-party path for the browser script and its events.
     *
     * The script goes out bare: through the session it would become the
     * "previous URL" that redirect()->back() returns to. The events keep the
     * session, for the signed-in user, but not CSRF: the script posts them
     * with sendBeacon, and they can do no more than a public key can.
     */
    private function registerRoutes(): void
    {
        /** @var string|null $path */
        $path = config('mettr.proxy_path');

        if ($path === null || $path === '') {
            return;
        }

        Route::get($path.'/script.js', ScriptController::class)->name('mettr.script');

        Route::post($path.'/events', EventsController::class)
            ->middleware(['web', 'throttle:300,1'])
            ->withoutMiddleware(ValidateCsrfToken::class)
            ->name('mettr.events');
    }

    /**
     * What @mettr writes in the <head>: the script tag with the site's
     * public key, or nothing while mettr is off. Without the proxy the
     * script talks to mettr itself, so the tag names the user signed in
     * with their id's signature (Client::userSignature), which mettr
     * checks; through the proxy the server adds the user to each event.
     * Nothing for staff by the gate: without the proxy the script talks
     * to mettr itself, where the gate never runs.
     */
    public static function scriptTag(): string
    {
        $publicKey = config('mettr.public_key');

        if (config('mettr.enabled') !== true || ! is_string($publicKey) || $publicKey === '' || resolve(Client::class)->isStaff()) {
            return '';
        }

        /** @var string|null $path */
        $path = config('mettr.proxy_path');
        /** @var string $endpoint */
        $endpoint = config('mettr.endpoint');

        $attributes = $path === null || $path === ''
            ? ['data-key' => $publicKey, ...self::signedIn(), 'src' => $endpoint.'/script.js']
            : ['data-key' => $publicKey, 'data-api' => '/'.$path.'/events', 'src' => '/'.$path.'/script.js'];

        $html = '<script defer';

        foreach ($attributes as $name => $value) {
            $html .= ' '.$name.'="'.e($value).'"';
        }

        return $html.'></script>';
    }

    /**
     * The user signed in and their signature, for the tag; nothing for a
     * visitor or without a secret key.
     *
     * @return array<string, string>
     */
    private static function signedIn(): array
    {
        $client = resolve(Client::class);
        $userId = $client->userId();
        $signature = $userId === null ? null : $client->userSignature($userId);

        return $userId === null || $signature === null ? [] : ['data-user' => $userId, 'data-user-sig' => $signature];
    }

    private function registerListeners(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if (config('mettr.track.logins') === true) {
                $this->client()->event('login', [], $this->id($event->user->getAuthIdentifier()));
            }
        });

        Event::listen(Registered::class, function (Registered $event): void {
            if (config('mettr.track.signups') === true) {
                $this->client()->event('signup', [], $this->id($event->user->getAuthIdentifier()));
            }
        });

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $job = $event->job->resolveName();

            // Our own batch failing must not report itself, round and round.
            if (config('mettr.track.failed_jobs') === true && $job !== SendEvents::class) {
                $this->client()->event('job_failed', [
                    'job' => $job,
                    'queue' => $event->job->getQueue(),
                    'exception' => $event->exception::class,
                ]);
            }
        });

        // The app's own activity log, as it is written (activity_log.live);
        // the model is the one spatie/laravel-activitylog is set to use.
        /** @var string $activity */
        $activity = config('activitylog.activity_model', 'Spatie\\Activitylog\\Models\\Activity');
        Event::listen('eloquent.created: '.$activity, function (Model $row): void {
            $this->app->make(ActivityLogMirror::class)($row);
        });

        // Queue workers and long commands never reach "terminating" between
        // jobs: what a job recorded goes when the job ends.
        Event::listen([JobProcessed::class, JobFailed::class, CommandFinished::class], function (): void {
            $this->client()->flush();
        });
    }

    /**
     * Exceptions as error events: the class only, never the message (it may
     * hold what the app's users typed).
     */
    private function registerExceptionReporting(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if (! $handler instanceof Handler) {
                return;
            }

            $handler->reportable(function (Throwable $exception): void {
                if (config('mettr.track.exceptions') === true && ! $exception instanceof DeliveryFailed) {
                    $this->client()->error('exception', ['class' => $exception::class]);
                }
            });
        });
    }

    private function id(mixed $id): ?string
    {
        return is_scalar($id) ? (string) $id : null;
    }

    private function client(): Client
    {
        return $this->app->make(Client::class);
    }
}
