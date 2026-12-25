<?php

namespace App\Services\Threads;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Runs an action once per key and replays its stored result, so a client that
 * lost the answer can repeat a request without repeating its effect.
 */
class SendKeys
{
    // Runner commands have no time limit, so the lock can in principle expire mid-action; the sender checks the database for a recorded send key before it acts.
    private const LOCK_SECONDS = 180;

    // A browser keeps an unsent message for 7 days (KEEP_FOR_MS in outboxStore.ts) and may send it again with the same key; not every
    // path records that key on a message row, so this result is what stops the message from acting twice.
    private const RESULT_DAYS = 8;

    public function __construct(private readonly int $lockWaitSeconds = 5) {}

    /**
     * $whileBusy answers a repeat that arrives while the first request still holds the lock, when it can tell the outcome already.
     *
     * @param  Closure(): array<string, mixed>  $action
     * @param  (Closure(): (array<string, mixed>|null))|null  $whileBusy
     * @return array<string, mixed>
     */
    public function once(string $key, Closure $action, ?Closure $whileBusy = null): array
    {
        try {
            return Cache::lock("{$key}:lock", self::LOCK_SECONDS)->block($this->lockWaitSeconds, function () use ($key, $action): array {
                $stored = Cache::get($key);

                if (is_array($stored)) {
                    return $stored;
                }

                $result = $action();
                Cache::put($key, $result, now()->addDays(self::RESULT_DAYS));

                return $result;
            });
        } catch (LockTimeoutException) {
            $answer = $whileBusy === null ? null : $whileBusy();

            if ($answer !== null) {
                return $answer;
            }

            throw new HttpException(503, 'Yak is still handling this request. Try again in a moment.');
        }
    }
}
