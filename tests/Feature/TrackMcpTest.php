<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mettr\Laravel\Tests\TestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

const ASSISTANT = 'Claude-User (claude-code/2.1; +https://support.anthropic.com/)';

/*
 * A stand-in MCP server: it answers each request with what the test says,
 * or a result echoing the method, and a tool named "fails" with isError.
 */
beforeEach(function (): void {
    fakeMettr();
    config(['mettr.response_time_sample' => 1.0]);

    Route::post('/mcp', function (Request $request): Response {
        $answer = $request->header('X-Answer');

        if ($answer === 'stream') {
            return new StreamedResponse(static function (): void {
                echo 'data: {}';
            }, 200, ['Content-Type' => 'text/event-stream']);
        }

        if (is_string($answer)) {
            return new Response($answer, (int) $request->header('X-Status', '200'), ['Content-Type' => 'application/json']);
        }

        $body = json_decode((string) $request->getContent(), true);
        $reply = static fn (mixed $message): array => [
            'jsonrpc' => '2.0',
            'id' => is_array($message) ? $message['id'] ?? null : null,
            'result' => is_array($message) && ($message['params']['name'] ?? null) === 'fails'
                ? ['isError' => true, 'content' => [['type' => 'text', 'text' => '  The schema "secret.xsd" was not found.  ']]]
                : ['content' => []],
        ];

        return new JsonResponse(is_array($body) && array_is_list($body) ? array_map($reply, $body) : $reply((array) $body), headers: $request->header('X-Session') === null ? [] : ['Mcp-Session-Id' => $request->header('X-Session')]);
    })->middleware('mettr.mcp');

    Route::post('/mcp-locked', fn (): Response => new Response('', 401))->middleware('mettr.mcp');
});

/**
 * @param  array<string, mixed>|list<array<string, mixed>>  $body
 * @param  array<string, string>  $headers
 * @return TestResponse<Response>
 */
function callMcp(array $body, array $headers = [], string $path = '/mcp'): TestResponse
{
    /** @var TestCase $test */
    $test = test();

    return $test->postJson($path, $body, ['User-Agent' => ASSISTANT, ...$headers]);
}

/**
 * @param  array<string, mixed>  $params
 * @return array<string, mixed>
 */
function rpc(string $method, array $params = [], int|string $id = 1): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
}

/**
 * The _meta of a request since MCP 2026-07-28.
 *
 * @return array<string, mixed>
 */
function meta(string $client = 'claude-ai', string $version = '1.0.0'): array
{
    return ['_meta' => [
        'io.modelcontextprotocol/clientInfo' => ['name' => $client, 'version' => $version],
        'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
    ]];
}

it('sends a tool call with its client, outcome and time, never the address, user agent or page', function (): void {
    $this->actingAs($this->user(7));

    callMcp(rpc('tools/call', ['name' => 'validate_xml', 'arguments' => ['xml' => '<secret/>'], ...meta()]))->assertOk();

    expect(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0])->toMatchArray(['type' => 'event', 'name' => 'mcp.tool', 'user_id' => '7'])
        ->and(sentEvents()[0])->not->toHaveKeys(['ip', 'user_agent', 'url'])
        ->and(sentEvents()[0]['props'])->toMatchArray([
            'tool' => 'validate_xml', 'client' => 'claude-ai', 'client_version' => '1.0.0',
            'protocol' => '2026-07-28', 'outcome' => 'ok',
        ])
        ->and(sentEvents()[0]['props']['duration_ms'])->toBeInt()
        ->and(json_encode(sentEvents()))->not->toContain('secret');
});

it('names each kind of call, and leaves lists, pings and notifications out', function (): void {
    callMcp([
        rpc('server/discover', meta(), 1),
        rpc('resources/read', ['uri' => 'docs://schemas/ubl?token=abc#part', ...meta()], 2),
        rpc('prompts/get', ['name' => 'review', ...meta()], 3),
        rpc('tools/list', meta(), 4),
        rpc('ping', [], 5),
        ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        'not a message',
        rpc('tools/call', ['name' => '', ...meta()], 6),
    ])->assertOk();

    expect(array_column(sentEvents(), 'name'))->toBe(['mcp.connect', 'mcp.resource', 'mcp.prompt', 'mcp.tool'])
        ->and(sentEvents()[1]['props']['resource'])->toBe('docs://schemas/ubl')
        ->and(sentEvents()[2]['props']['prompt'])->toBe('review')
        ->and(sentEvents()[3]['props'])->not->toHaveKey('tool');
});

it('tells a tool\'s own error, keeping its message only when told to', function (): void {
    callMcp(rpc('tools/call', ['name' => 'fails', ...meta()]));
    config(['mettr.mcp.errors' => true]);
    callMcp(rpc('tools/call', ['name' => 'fails', ...meta()]));

    expect(sentEvents()[0]['props'])->toMatchArray(['outcome' => 'tool_error'])->not->toHaveKey('error')
        ->and(sentEvents()[1]['props'])->toMatchArray(['outcome' => 'tool_error', 'error' => 'The schema "secret.xsd" was not found.']);
});

it('tells a json-rpc error by its code and status', function (): void {
    config(['mettr.mcp.errors' => true]);
    $error = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32602, 'message' => str_repeat('x', 300)]]);

    callMcp(rpc('tools/call', ['name' => 'a', ...meta()]), ['X-Answer' => (string) $error, 'X-Status' => '400']);
    callMcp(rpc('tools/call', ['name' => 'a', ...meta()]), ['X-Answer' => '{"jsonrpc":"2.0","id":1,"error":{"code":"odd"}}']);

    expect(sentEvents()[0]['props'])->toMatchArray(['outcome' => 'error', 'status' => 400, 'error_code' => -32602])
        ->and(mb_strlen(sentEvents()[0]['props']['error']))->toBe(200)
        ->and(sentEvents()[1]['props'])->toMatchArray(['outcome' => 'error'])->not->toHaveKeys(['error_code', 'error', 'status']);
});

it('tells a call refused at the door', function (string $status, string $outcome): void {
    callMcp(rpc('tools/call', ['name' => 'a', ...meta()]), ['X-Answer' => '', 'X-Status' => $status]);

    expect(sentEvents()[0]['props'])->toMatchArray(['outcome' => $outcome, 'status' => (int) $status]);
})->with([
    ['401', 'sign_in'],
    ['403', 'forbidden'],
    ['429', 'throttled'],
    ['502', 'failed'],
]);

it('counts the 401 that sends a client to sign in, from a middleware after it', function (): void {
    callMcp(rpc('initialize', ['clientInfo' => ['name' => 'claude-ai', 'version' => '0.1'], 'protocolVersion' => '2025-06-18']), path: '/mcp-locked')
        ->assertUnauthorized();

    expect(sentEvents())->toHaveCount(1)
        ->and(sentEvents()[0])->toMatchArray(['name' => 'mcp.connect'])
        ->and(sentEvents()[0]['props'])->toMatchArray(['client' => 'claude-ai', 'client_version' => '0.1', 'protocol' => '2025-06-18', 'outcome' => 'sign_in', 'status' => 401]);
});

it('remembers an older client by its session, sending a hash of it, never the session', function (): void {
    callMcp(rpc('initialize', ['clientInfo' => ['name' => 'Cursor', 'version' => '1.7'], 'protocolVersion' => '2025-06-18']), ['X-Session' => 'session-1']);
    callMcp(rpc('tools/call', ['name' => 'a']), ['Mcp-Session-Id' => 'session-1', 'MCP-Protocol-Version' => '2025-06-18']);

    expect(sentEvents()[1]['props'])->toMatchArray([
        'client' => 'Cursor', 'client_version' => '1.7', 'protocol' => '2025-06-18',
        'session' => hash('sha256', 'session-1'),
    ])
        ->and(sentEvents()[0]['props']['session'])->toBe(hash('sha256', 'session-1'))
        ->and(json_encode(sentEvents()))->not->toContain('session-1');
});

it('names a client that never said by its user agent\'s first word, or not at all', function (): void {
    callMcp(rpc('tools/call', ['name' => 'a']));
    callMcp(rpc('tools/call', ['name' => 'a']), ['User-Agent' => '']);
    callMcp(rpc('tools/call', ['name' => 'a', '_meta' => ['io.modelcontextprotocol/clientInfo' => ['name' => '']]]), ['Mcp-Session-Id' => 'unknown']);

    expect(sentEvents()[0]['props']['client'])->toBe('Claude-User')
        ->and(sentEvents()[1]['props'])->not->toHaveKey('client')
        ->and(sentEvents()[2]['props']['client'])->toBe('Claude-User');
});

it('sends a streamed answer\'s calls without an outcome', function (): void {
    callMcp(rpc('tools/call', ['name' => 'a', ...meta()]), ['X-Answer' => 'stream'])->assertOk();

    expect(sentEvents()[0]['props'])->toHaveKey('tool')->not->toHaveKey('outcome');
});

it('sends no outcome for a call the answer does not mention', function (): void {
    callMcp(rpc('tools/call', ['name' => 'a', ...meta()]), ['X-Answer' => 'not json']);
    callMcp(rpc('tools/call', ['name' => 'a', ...meta()]), ['X-Answer' => '[1, {"id": 9, "result": {}}]']);

    expect(sentEvents()[0]['props'])->not->toHaveKey('outcome')
        ->and(sentEvents()[1]['props'])->not->toHaveKey('outcome');
});

it('sends no crawl, 404 or timing for anything on the route, a list or a bad body included', function (): void {
    callMcp(rpc('tools/list'))->assertOk();
    $this->call('POST', '/mcp', server: ['HTTP_USER_AGENT' => ASSISTANT, 'HTTP_X_ANSWER' => '', 'HTTP_X_STATUS' => '404'], content: 'nope');

    expect(sentEvents())->toBe([]);
});

it('sends nothing for staff, nor while mettr is off', function (): void {
    Gate::define('staff', fn (): bool => true);
    config(['mettr.staff_gate' => 'staff']);
    $this->actingAs($this->user(1));

    callMcp(rpc('tools/call', ['name' => 'a', ...meta()]));

    config(['mettr.staff_gate' => null, 'mettr.enabled' => false]);
    callMcp(rpc('tools/call', ['name' => 'a', ...meta()]));

    expect(sentEvents())->toBe([]);
});

it('never breaks the call when counting it fails', function (): void {
    Cache::shouldReceive('get')->andThrow(new RuntimeException('cache down'));

    callMcp(rpc('tools/call', ['name' => 'a']), ['Mcp-Session-Id' => 's'])->assertOk();

    expect(sentEvents())->toBe([]);
});
