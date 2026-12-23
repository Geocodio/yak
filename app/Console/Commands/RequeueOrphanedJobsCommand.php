<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Queue\RedisQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/**
 * Hands every job a dead worker still holds back to its queue.
 *
 * The entrypoint of the all-in-one container runs this before cbox-init starts
 * any worker. A deploy runs it in a new worker container whose workers still wait
 * with their first job, when it found no other worker container.
 * At that moment no worker of this install holds a job.
 * So every reservation left in Redis belongs to a worker that was killed,
 * by a deploy that outlasted the stop timeout, a crash or a host reboot.
 * Left alone, such a job only comes back after `retry_after` (2h10m), and
 * whatever waits on it shows "in progress" the whole time.
 *
 * The reservation's expiry is set to now, so the first worker that polls
 * the queue moves it back with Laravel's own migration. The attempt the
 * killed worker used still counts: a job that has used all its tries fails
 * through its `failed()` handler, which tells the person.
 */
#[Signature('yak:queue:requeue-orphans')]
#[Description('Hand jobs held by dead workers back to their queues; run only while no worker is running')]
class RequeueOrphanedJobsCommand extends Command
{
    public function handle(): int
    {
        $queue = Queue::connection();

        if (! $queue instanceof RedisQueue) {
            return self::SUCCESS;
        }

        $redis = $queue->getConnection();
        $prefix = (string) config('database.redis.options.prefix', '');
        $now = now()->getTimestamp();
        $requeued = 0;

        foreach ($redis->keys('queues:*:reserved') as $prefixedKey) {
            $key = str_starts_with((string) $prefixedKey, $prefix) ? substr((string) $prefixedKey, strlen($prefix)) : (string) $prefixedKey;

            foreach ($redis->zrange($key, 0, -1) as $payload) {
                $redis->zadd($key, $now - 1, $payload);
                $requeued++;

                $job = json_decode((string) $payload, true);
                Log::channel('yak')->warning('Requeued a job its worker never finished', [
                    'queue' => substr($key, strlen('queues:'), -strlen(':reserved')),
                    'job' => is_array($job) ? ($job['displayName'] ?? null) : null,
                    'uuid' => is_array($job) ? ($job['uuid'] ?? null) : null,
                    'attempts' => is_array($job) ? ($job['attempts'] ?? null) : null,
                ]);
            }
        }

        $this->components->info("Requeued {$requeued} job(s) left by stopped workers.");

        return self::SUCCESS;
    }
}
