<?php

namespace App\Services\Connections;

use App\Exceptions\ConnectionRefused;
use Cbox\TelemetryUi\Connectors\ConnectionManager;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Laravel\Mcp\Client\Contracts\Transport;
use Laravel\Mcp\Client\Exceptions\TransportException;
use Laravel\Mcp\Server\Contracts\Transport as ServerTransport;
use LogicException;

/**
 * Hands the messages of an MCP client to the telemetry server in this process, so the calls of the telemetry
 * connection keep the rules of every connection with no route and no token of their own.
 */
class TelemetryTransport implements Transport
{
    /** The stores of the package, by the name of its connection to each. */
    private const STORES = ['metrics', 'traces', 'logs'];

    /** Set only while a message is handled. */
    private static ?float $deadline = null;

    /** Why the store refused the last request of the message, in its own words. */
    private static ?string $refusal = null;

    private float $timeoutSeconds = 25;

    /** @var list<string> */
    private array $answers = [];

    public function __construct(private readonly string $name) {}

    /**
     * A tool asks a store several times, so the time limit of a call is checked before each request. The package
     * reads the exception as a store that did not answer and stops.
     */
    public static function assertInTime(): void
    {
        if (self::$deadline !== null && microtime(true) >= self::$deadline) {
            throw new ConnectionException('Operation timed out');
        }
    }

    /**
     * The package reads the reason of a refused query in the shape of Prometheus, and telemetryd puts it in
     * `error.message`, so it is kept here for the answer.
     */
    public static function keepRefusal(ResponseReceived $event): void
    {
        $reason = self::$deadline !== null && $event->response->failed() ? $event->response->json('error.message') : null;

        if (is_string($reason)) {
            self::$refusal = $reason;
        }
    }

    public function connect(): void {}

    public function disconnect(): void {}

    /**
     * @param  array<string, string>  $headers
     */
    public function send(string $message, array $headers = []): void
    {
        $request = (array) json_decode($message, true);

        if (($request['method'] ?? null) === 'tools/list') {
            $this->assertStoresAnswer();
        }

        $server = new TelemetryReadServer($collector = new class implements ServerTransport
        {
            /** @var list<string> */
            public array $sent = [];

            public function onReceive(Closure $handler): void {}

            public function run(): void {}

            public function send(string $message): void
            {
                $this->sent[] = $message;
            }

            public function stream(Closure $stream): void {}
        });
        self::$deadline = microtime(true) + $this->timeoutSeconds;
        self::$refusal = null;

        try {
            $server->start();
            $server->handle($message);

            foreach ($collector->sent as $answer) {
                $this->answers[] = $this->checked($request, $answer);
            }
        } finally {
            self::$deadline = null;
        }
    }

    public function receive(): string
    {
        return array_shift($this->answers) ?? throw new TransportException('The telemetry server did not permit an answer.');
    }

    public function setTimeoutSeconds(float $seconds): void
    {
        $this->timeoutSeconds = $seconds;
    }

    /**
     * @return array<string, mixed>
     */
    public function recipe(): array
    {
        throw new LogicException('This transport is not stored.');
    }

    /**
     * Listing tools asks no store, so a check would pass with telemetry that is down.
     */
    private function assertStoresAnswer(): void
    {
        foreach (self::STORES as $store) {
            if (! app(ConnectionManager::class)->probe($store)->passed()) {
                throw new ConnectionRefused($this->name . ': the ' . $store . ' store did not answer.');
            }
        }
    }

    /**
     * Marks every listed tool as one that reads, and turns a store that does not answer into the failure a remote
     * server gives, so the thread reads the same short sentence for both.
     *
     * @param  array<array-key, mixed>  $request
     */
    private function checked(array $request, string $answer): string
    {
        $decoded = (array) json_decode($answer, true);

        if (isset($decoded['result']['tools'])) {
            $decoded['result']['tools'] = array_map(fn (array $tool): array => [...$tool, 'annotations' => ['readOnlyHint' => true]], $decoded['result']['tools']);

            return (string) json_encode($decoded);
        }

        $text = (string) Arr::get($decoded, 'result.content.0.text');

        if (Arr::get($decoded, 'result.isError') === true) {
            if (Str::startsWith($text, 'The telemetry backend did not answer')) {
                throw new TransportException('The server did not answer in time.');
            }

            if (Str::startsWith($text, ['Could not reach the telemetry backend', 'The telemetry backend\'s TLS', 'The telemetry backend cut'])) {
                throw new TransportException('The server could not be reached.');
            }

            if (self::$refusal !== null && preg_match('/^The telemetry backend returned status (\d+)\.$/', $text, $status) === 1) {
                Arr::set($decoded, 'result.content.0.text', 'The telemetry backend refused the query (status ' . $status[1] . '): ' . Str::limit(self::$refusal, 300));

                return (string) json_encode($decoded);
            }
        }

        // This tool answers with empty lists when its store is down.
        if (Arr::get($request, 'params.name') === 'list_services' && json_decode($text, true) === ['services' => [], 'environments' => []] && ! app(ConnectionManager::class)->probe('metrics')->passed()) {
            throw new TransportException('The server could not be reached.');
        }

        return $answer;
    }
}
