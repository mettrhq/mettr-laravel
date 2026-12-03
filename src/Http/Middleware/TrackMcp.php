<?php

declare(strict_types=1);

namespace Mettr\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Mettr\Laravel\Client;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * On the route of the app's own MCP server: each call an AI assistant
 * makes (a handshake, a tool, a resource, a prompt) goes to mettr as an
 * `mcp.*` event, with the client, how the call ended and how long it
 * took. Put it first on the route, before the auth middleware, so the
 * 401 that sends a client to sign in is counted too:
 *
 *     Mcp::web('/mcp', AppServer::class)->middleware(['mettr.mcp', 'auth:api']);
 *
 * What a call was about is sent (the tool's, resource's or prompt's
 * name), never what it carried or what came back; a failed call's error
 * message only when mettr.mcp.errors says so (it may quote the user).
 * Nothing about the client's address or user agent is sent: they are the
 * assistant's servers', not the person's (the app's contract, McpCalls).
 */
final readonly class TrackMcp
{
    /** The event of each JSON-RPC method recorded; the rest (lists, pings) are not. */
    public const array METHODS = [
        'initialize' => 'mcp.connect',
        'server/discover' => 'mcp.connect',
        'tools/call' => 'mcp.tool',
        'resources/read' => 'mcp.resource',
        'prompts/get' => 'mcp.prompt',
    ];

    /** The prop naming what was called, by event. */
    private const array TARGETS = ['mcp.tool' => 'tool', 'mcp.resource' => 'resource', 'mcp.prompt' => 'prompt'];

    /** Where MCP 2026-07-28 puts the client and the protocol in each request. */
    private const string CLIENT_INFO = 'io.modelcontextprotocol/clientInfo';

    private const string PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';

    /** An older client's session, named by the server on initialize. */
    private const string SESSION_HEADER = 'Mcp-Session-Id';

    public const int ERROR_LENGTH = 200;

    /** How long an older client's name is remembered for its session. */
    private const int SESSION_SECONDS = 86_400;

    public function __construct(private Client $client) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $calls = $this->calls($request);
        $started = microtime(true);
        $response = $next($request);

        // TrackRequests sends no crawl, 404 or timing for it, a list or a
        // ping included.
        $request->attributes->set('mettr.mcp', true);

        if ($calls === []) {
            return $response;
        }

        // Never let counting break the call: the client has its answer.
        try {
            $this->record($request, $response, $calls, (int) round((microtime(true) - $started) * 1000));
        } catch (Throwable) {
            // The call itself went through.
        }

        return $response;
    }

    /**
     * @param  list<array{id: string, method: string, params: array<string, mixed>}>  $calls
     */
    private function record(Request $request, Response $response, array $calls, int $ms): void
    {
        $replies = $this->replies($response);
        $session = $this->session($request, $response);

        foreach ($calls as $call) {
            $name = self::METHODS[$call['method']];
            $client = $this->clientOf($request, $call, $session);
            $target = self::TARGETS[$name] ?? null;

            $this->client->mcp($name, array_filter([
                ...($target === null ? [] : [$target => $this->target($call)]),
                'client' => $client['name'],
                'client_version' => $client['version'],
                'protocol' => $this->protocol($request, $call),
                ...$this->outcome($response, $replies[$call['id']] ?? null),
                'duration_ms' => $ms,
                // Names the visitor when no user is signed in (mettr takes
                // it out); a hash, never the session itself.
                'session' => $session === null ? null : hash('sha256', $session),
            ], static fn (mixed $value): bool => $value !== null && $value !== ''));
        }
    }

    /**
     * The requests of the body that mettr records (a batch may hold
     * several; a notification has no id and no answer).
     *
     * @return list<array{id: string, method: string, params: array<string, mixed>}>
     */
    private function calls(Request $request): array
    {
        $body = json_decode((string) $request->getContent(), true);

        if (! is_array($body)) {
            return [];
        }

        $calls = [];

        foreach (array_is_list($body) ? $body : [$body] as $message) {
            if (! is_array($message) || ! isset($message['id']) || ! is_string($message['method'] ?? null) || ! isset(self::METHODS[$message['method']])) {
                continue;
            }

            /** @var array<string, mixed> $params */
            $params = is_array($message['params'] ?? null) ? $message['params'] : [];
            $calls[] = ['id' => $this->key($message['id']), 'method' => $message['method'], 'params' => $params];
        }

        return $calls;
    }

    /**
     * The JSON-RPC answers of the response by the id they answer. A
     * streamed answer cannot be read here: its calls go without an outcome.
     *
     * @return array<string, array<string, mixed>>
     */
    private function replies(Response $response): array
    {
        if ($response instanceof StreamedResponse) {
            return [];
        }

        $body = json_decode((string) $response->getContent(), true);

        if (! is_array($body)) {
            return [];
        }

        $replies = [];

        foreach (array_is_list($body) ? $body : [$body] as $reply) {
            if (is_array($reply) && array_key_exists('id', $reply)) {
                /** @var array<string, mixed> $reply */
                $replies[$this->key($reply['id'])] = $reply;
            }
        }

        return $replies;
    }

    /**
     * How the call ended: refused at the door (sign_in, forbidden,
     * throttled, failed, with the status), a JSON-RPC error, the tool's
     * own error, or ok.
     *
     * @param  array<string, mixed>|null  $reply
     * @return array<string, string|int|null>
     */
    private function outcome(Response $response, ?array $reply): array
    {
        $status = $response->getStatusCode();
        $failed = $status >= 400 ? ['status' => $status] : [];

        if (is_array($reply['error'] ?? null)) {
            $code = $reply['error']['code'] ?? null;

            return ['outcome' => 'error', ...$failed, 'error_code' => is_int($code) ? $code : null, 'error' => $this->message($reply['error']['message'] ?? null)];
        }

        if ($status >= 400) {
            return ['outcome' => match ($status) {
                401 => 'sign_in',
                403 => 'forbidden',
                429 => 'throttled',
                default => 'failed',
            }, ...$failed];
        }

        if ($reply === null) {
            return [];
        }

        $result = is_array($reply['result'] ?? null) ? $reply['result'] : [];

        if (($result['isError'] ?? false) === true) {
            $content = is_array($result['content'] ?? null) ? $result['content'] : [];
            $first = is_array($content[0] ?? null) ? $content[0] : [];

            return ['outcome' => 'tool_error', 'error' => $this->message($first['text'] ?? null)];
        }

        return ['outcome' => 'ok'];
    }

    /**
     * A failure's message, cut short, only when the app says to keep it.
     */
    private function message(mixed $message): ?string
    {
        if (config('mettr.mcp.errors') !== true || ! is_string($message)) {
            return null;
        }

        return mb_substr(trim($message), 0, self::ERROR_LENGTH);
    }

    /**
     * The tool's or prompt's name, or the resource's address without its
     * query (what it was about, not what it carried).
     *
     * @param  array{id: string, method: string, params: array<string, mixed>}  $call
     */
    private function target(array $call): ?string
    {
        $value = $call['method'] === 'resources/read' ? ($call['params']['uri'] ?? null) : ($call['params']['name'] ?? null);

        if (! is_string($value) || $value === '') {
            return null;
        }

        if ($call['method'] === 'resources/read') {
            $value = (string) preg_replace('/[?#].*$/s', '', $value);
        }

        return mb_substr($value, 0, 200);
    }

    /**
     * The client by what it said of itself: in each request since MCP
     * 2026-07-28, in its initialize before (remembered for its session),
     * else the first word of its user agent ("Claude-User", "Cursor").
     *
     * @param  array{id: string, method: string, params: array<string, mixed>}  $call
     * @return array{name: string|null, version: string|null}
     */
    private function clientOf(Request $request, array $call, ?string $session): array
    {
        $meta = is_array($call['params']['_meta'] ?? null) ? $call['params']['_meta'] : [];
        $info = $meta[self::CLIENT_INFO] ?? ($call['method'] === 'initialize' ? ($call['params']['clientInfo'] ?? null) : null);
        $key = $session === null ? null : 'mettr:mcp:'.hash('sha256', $session);

        if (is_array($info) && is_string($info['name'] ?? null) && $info['name'] !== '') {
            $client = [
                'name' => mb_substr($info['name'], 0, 100),
                'version' => is_string($info['version'] ?? null) ? mb_substr($info['version'], 0, 50) : null,
            ];

            if ($key !== null) {
                Cache::put($key, $client, self::SESSION_SECONDS);
            }

            return $client;
        }

        /** @var array{name: string|null, version: string|null}|null $remembered */
        $remembered = $key === null ? null : Cache::get($key);

        if (is_array($remembered)) {
            return $remembered;
        }

        $agent = (string) $request->userAgent();

        return ['name' => preg_match('/^[^\s\/;(]+/', $agent, $match) === 1 ? mb_substr($match[0], 0, 100) : null, 'version' => null];
    }

    /**
     * The protocol the call speaks.
     *
     * @param  array{id: string, method: string, params: array<string, mixed>}  $call
     */
    private function protocol(Request $request, array $call): ?string
    {
        $meta = is_array($call['params']['_meta'] ?? null) ? $call['params']['_meta'] : [];
        $version = $meta[self::PROTOCOL_VERSION]
            ?? ($call['method'] === 'initialize' ? ($call['params']['protocolVersion'] ?? null) : null)
            ?? $request->header('MCP-Protocol-Version');

        return is_string($version) && $version !== '' ? mb_substr($version, 0, 20) : null;
    }

    /**
     * An older client's session: the one it sends, or the one the server
     * names for it on initialize.
     */
    private function session(Request $request, Response $response): ?string
    {
        $session = $request->header(self::SESSION_HEADER) ?? $response->headers->get(self::SESSION_HEADER);

        return is_string($session) && $session !== '' ? $session : null;
    }

    private function key(mixed $id): string
    {
        return json_encode($id) ?: 'null';
    }
}
