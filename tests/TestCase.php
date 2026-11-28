<?php

declare(strict_types=1);

namespace Mettr\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mettr\Laravel\MettrServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Symfony\Component\HttpFoundation\Response;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        // Nothing leaves a test for the real mettr.
        Http::preventStrayRequests();
    }

    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [MettrServiceProvider::class];
    }

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var Repository $config */
        $config = $app->make('config');

        $config->set('mettr.enabled', true);
        $config->set('mettr.endpoint', 'https://mettr.test');
        $config->set('mettr.secret_key', 'sk_secret');
        $config->set('mettr.public_key', 'pk_public');
        $config->set('mettr.response_time_sample', 0.0);
    }

    /**
     * POST a body to the proxy as the browser script does: text/plain, JSON
     * inside.
     *
     * @return TestResponse<Response>
     */
    public function beacon(string $body): TestResponse
    {
        return $this->call('POST', '/_live/events', server: [
            'CONTENT_TYPE' => 'text/plain',
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_USER_AGENT' => 'Mozilla/5.0',
        ], content: $body);
    }

    protected function user(mixed $id = 7): GenericUser
    {
        return new GenericUser(['id' => $id]);
    }
}
