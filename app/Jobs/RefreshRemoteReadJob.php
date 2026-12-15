<?php

namespace App\Jobs;

use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Laravel\SerializableClosure\SerializableClosure;
use Throwable;

/**
 * Runs the fetcher of one {@see RemoteRead::read()} key, stores the result (or the failure, keeping the
 * last good data) and tells the audience, whatever the outcome.
 */
class RefreshRemoteReadJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = RemoteRead::REFRESH_LOCK_SECONDS;

    public function __construct(
        public readonly string $key,
        public readonly SerializableClosure $fetch,
        public readonly RemoteAudience $audience,
    ) {
        $this->onQueue('default');
    }

    public function uniqueId(): string
    {
        return $this->key;
    }

    public function handle(): void
    {
        try {
            RemoteRead::put($this->key, ($this->fetch->getClosure())());
        } catch (Throwable $exception) {
            Log::warning('Remote read failed', ['key' => $this->key, 'exception' => $exception::class, 'message' => $exception->getMessage()]);
            RemoteRead::putFailure($this->key, self::shortMessage($exception));
        } finally {
            RemoteRead::clearRefreshing($this->key);
            $this->audience->notify();
        }
    }

    /**
     * A fixed reason for the page. The exception text can carry hosts, URLs or tokens, so it stays in the log.
     */
    private static function shortMessage(Throwable $exception): string
    {
        return match (true) {
            $exception instanceof ConnectionException => 'The service did not answer.',
            $exception instanceof RequestException && $exception->response->serverError() => 'The service had an error.',
            $exception instanceof RequestException => 'The service refused the request.',
            default => 'The read failed.',
        };
    }
}
