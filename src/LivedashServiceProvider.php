<?php

declare(strict_types=1);

namespace Livedash\Laravel;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Registered;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel as KernelContract;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livedash\Laravel\Console\ImportActivityLog;
use Livedash\Laravel\Exceptions\DeliveryFailed;
use Livedash\Laravel\Http\Controllers\EventsController;
use Livedash\Laravel\Http\Controllers\ScriptController;
use Livedash\Laravel\Http\Middleware\TrackRequests;
use Livedash\Laravel\Jobs\SendEvents;
use Throwable;

final class LivedashServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/livedash.php', 'livedash');
        $this->app->singleton(Client::class);
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/livedash.php' => config_path('livedash.php')], 'livedash-config');
        $this->commands([ImportActivityLog::class]);

        $this->registerRoutes();
        Blade::directive('livedash', static fn (): string => '<?php echo \\'.self::class.'::scriptTag(); ?>');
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
        $path = config('livedash.proxy_path');

        if ($path === null || $path === '') {
            return;
        }

        Route::get($path.'/script.js', ScriptController::class)->name('livedash.script');

        Route::post($path.'/events', EventsController::class)
            ->middleware(['web', 'throttle:300,1'])
            ->withoutMiddleware(ValidateCsrfToken::class)
            ->name('livedash.events');
    }

    /**
     * What @livedash writes in the <head>: the script tag with the site's
     * public key, or nothing while livedash is off.
     */
    public static function scriptTag(): string
    {
        $publicKey = config('livedash.public_key');

        if (config('livedash.enabled') !== true || ! is_string($publicKey) || $publicKey === '') {
            return '';
        }

        /** @var string|null $path */
        $path = config('livedash.proxy_path');
        /** @var string $endpoint */
        $endpoint = config('livedash.endpoint');

        $attributes = $path === null || $path === ''
            ? ['data-key' => $publicKey, 'src' => $endpoint.'/script.js']
            : ['data-key' => $publicKey, 'data-api' => '/'.$path.'/events', 'src' => '/'.$path.'/script.js'];

        $html = '<script defer';

        foreach ($attributes as $name => $value) {
            $html .= ' '.$name.'="'.e($value).'"';
        }

        return $html.'></script>';
    }

    private function registerListeners(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if (config('livedash.track.logins') === true) {
                $this->client()->event('login', [], $this->id($event->user->getAuthIdentifier()));
            }
        });

        Event::listen(Registered::class, function (Registered $event): void {
            if (config('livedash.track.signups') === true) {
                $this->client()->event('signup', [], $this->id($event->user->getAuthIdentifier()));
            }
        });

        Event::listen(JobFailed::class, function (JobFailed $event): void {
            $job = $event->job->resolveName();

            // Our own batch failing must not report itself, round and round.
            if (config('livedash.track.failed_jobs') === true && $job !== SendEvents::class) {
                $this->client()->event('job_failed', [
                    'job' => $job,
                    'queue' => $event->job->getQueue(),
                    'exception' => $event->exception::class,
                ]);
            }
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
                if (config('livedash.track.exceptions') === true && ! $exception instanceof DeliveryFailed) {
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
