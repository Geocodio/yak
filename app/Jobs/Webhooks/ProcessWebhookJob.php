<?php

namespace App\Jobs\Webhooks;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Request;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;

/**
 * Runs the part of a webhook delivery that calls an outside service (a reply, a reaction, a comment, a re-run, a
 * lookup) after the request has verified the signature, recorded what it must and answered 200. It rebuilds the
 * request from the stored payload and calls a public method of the channel's webhook controller, so the decision
 * and the lookup it depends on run together here. With `$telemetry` the job records the delivery's outcome.
 */
class ProcessWebhookJob implements ShouldQueue
{
    use Queueable;

    /** Unlimited attempts, so releases while waiting for the overlap lock never end the job; the exception limit ends it. */
    public int $tries = 0;

    /** One exception fails a delivery whose handler is not safe to run twice; a retried one gets {@see self::IDEMPOTENT_EXCEPTIONS}. */
    public int $maxExceptions = 1;

    private const IDEMPOTENT_EXCEPTIONS = 3;

    /** @var list<int> Seconds to wait before a retry after an exception. */
    public array $backoff = [5, 30];

    /** The `default` worker stops a job after 30 seconds. */
    public int $timeout = 25;

    /**
     * @param  class-string  $handler
     * @param  array<string, mixed>  $payload
     * @param  list<mixed>  $arguments
     * @param  array{channel: string, event: string, properties?: array<string, mixed>}|null  $telemetry
     * @param  bool  $isIdempotent  the handler can run again after a failure without doing its work twice (it checks what it already recorded, as the inbound email does by Message-ID); the other channels dedupe in the request only, and their handlers create tasks and post replies, so they get one try
     */
    public function __construct(
        public readonly string $handler,
        public readonly string $method,
        public readonly array $payload = [],
        public readonly array $arguments = [],
        public readonly ?string $lockKey = null,
        public readonly ?array $telemetry = null,
        public readonly bool $isIdempotent = false,
    ) {
        $this->onQueue('default');

        if ($isIdempotent) {
            $this->maxExceptions = self::IDEMPOTENT_EXCEPTIONS;
        }
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return $this->lockKey === null ? [] : [(new WithoutOverlapping($this->lockKey))->releaseAfter(2)->expireAfter(60)];
    }

    /** A delivery that ends without running is reported, never lost quietly. */
    public function failed(\Throwable $exception): void
    {
        Log::error('A webhook delivery was not processed', [
            'handler' => $this->handler,
            'method' => $this->method,
            'event' => $this->telemetry['event'] ?? null,
            'lock' => $this->lockKey,
            'error' => $exception->getMessage(),
        ]);
        report($exception);

        $controller = app($this->handler);

        if (method_exists($controller, 'discardFailedDelivery')) {
            $controller->discardFailedDelivery($this->method, $this->arguments);
        }
    }

    public function handle(): void
    {
        $request = Request::create('/', 'POST', $this->payload);
        $controller = app($this->handler);
        $run = fn () => $controller->{$this->method}($request, ...$this->arguments);

        if ($this->telemetry === null) {
            $run();

            return;
        }

        $controller->recordWebhook($this->telemetry['channel'], $this->telemetry['event'], $run, $this->telemetry['properties'] ?? []);
    }
}
