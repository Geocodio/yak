<?php

namespace App\Jobs;

use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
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
            Log::warning('Remote read failed', ['key' => $this->key, 'exception' => $exception::class]);
            RemoteRead::putFailure($this->key, self::shortMessage($exception));
        } finally {
            RemoteRead::clearRefreshing($this->key);
            $this->audience->notify();
        }
    }

    /**
     * A one-line reason without the request URL or any token the exception text may carry.
     */
    private static function shortMessage(Throwable $exception): string
    {
        $firstLine = strtok($exception->getMessage(), "\n") ?: 'The request failed.';
        $clean = (string) preg_replace('#https?://\S+#', '', $firstLine);

        return mb_substr(trim($clean) ?: 'The request failed.', 0, 160);
    }
}
