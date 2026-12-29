<?php

namespace App\Console\Commands;

use App\Enums\SandboxServerState;
use App\Enums\TemplateCopyStatus;
use App\Jobs\Sandboxes\DeleteUnnamedSandboxJob;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Models\SandboxWarmup;
use App\Models\Thread;
use App\Services\Sandboxes\LostServers;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\ServerDrain;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateCopyQueue;
use App\Services\SandboxPoolUsage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

#[Signature('yak:sandbox-servers')]
#[Description('Keep the state of the sandbox servers and their template copies up to date')]
class SyncSandboxServersCommand extends Command
{
    private const int LIST_SECONDS = 30;

    private const int LEFTOVER_EVERY_SECONDS = 3600;

    private const int LIST_RETRY_SECONDS = 300;

    /** A runner decides what it lists, so both the answer and the rows made from it have a limit. */
    private const int LIST_MAX_BYTES = 1024 * 1024;

    private const int LEFTOVER_MAX = 100;

    private const int UNNAMED_MIN_SECONDS = 3600;

    public function handle(SandboxServers $servers, TemplateCopyQueue $queue, TemplateCopies $copies, SandboxPoolUsage $pool, ServerDrain $drain, LostServers $lost): int
    {
        // The page reads it from the cache: a request starts no process.
        rescue(fn () => $pool->refreshCache());

        $reachable = [];

        foreach ($queue->runners() as $server) {
            try {
                if ($this->keep($server, $servers)) {
                    $reachable[] = $server;
                }
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        rescue(fn () => $lost->sweep());

        SandboxServer::query()->whereIn('name', $reachable)->where('state', SandboxServerState::Draining)->get()
            ->each(fn (SandboxServer $server) => rescue(fn () => $drain->advance($server)));

        rescue(fn () => $queue->deletesEverywhere());
        rescue(fn () => $queue->copiesEverywhere());

        // Last: it waits on the runners, and nothing above needs it.
        foreach ($reachable as $server) {
            try {
                $this->scan($server, $servers, $copies);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return self::SUCCESS;
    }

    /** Writes down whether the server answers, and says whether it does. */
    private function keep(string $server, SandboxServers $servers): bool
    {
        $reading = $servers->reading($server);

        if ($reading === null && $this->isRemoved($server, $servers)) {
            // Its copy rows stay, for a server that comes back under this name.
            SandboxServer::query()->where('name', $server)->delete();

            return false;
        }

        $row = SandboxServer::query()->firstOrCreate(['name' => $server]);
        $answeredKey = SandboxServers::answeredKey($server);

        // A server that is new or back may have lost its containers, so it is scanned now.
        if ($row->wasRecentlyCreated || ($reading !== null && $row->unreachable_since !== null)) {
            Cache::forget($this->scanKey($server));
        }

        if ($reading === null) {
            $servers->noteSilence($server);

            if ($row->unreachable_since === null) {
                $answeredAt = $servers->answeredAt($server);
                $row->update(['unreachable_since' => $answeredAt !== null ? now()->setTimestamp($answeredAt) : now()]);
            }

            return false;
        }

        Cache::forever($answeredKey, $reading->at);
        Cache::forget(SandboxServers::silentSinceKey($server));

        if ($row->unreachable_since !== null) {
            $row->update(['unreachable_since' => null]);
        }

        return true;
    }

    /** A thread with a sandbox there keeps the server listed. */
    private function isRemoved(string $server, SandboxServers $servers): bool
    {
        return ! in_array($server, $servers->configured(), true)
            && Thread::query()->withoutGlobalScopes()->where('sandbox_host', $server)->doesntExist();
    }

    private function scanKey(string $server): string
    {
        return "sandbox-server-scan:{$server}";
    }

    private function scan(string $server, SandboxServers $servers, TemplateCopies $copies): void
    {
        // Before the key is taken, so the scan runs as soon as the pause ends.
        if ($servers->isPaused($server)) {
            return;
        }

        $key = $this->scanKey($server);

        if (! Cache::add($key, true, self::LEFTOVER_EVERY_SECONDS)) {
            return;
        }

        try {
            $this->compareWithServer($server, $copies);
        } catch (Throwable $failure) {
            Cache::put($key, true, self::LIST_RETRY_SECONDS);

            if ($failure instanceof ProcessTimedOutException) {
                $servers->pause($server);
            }

            throw $failure;
        }
    }

    /**
     * A ready row without a container is copied again. A container without a row gets one, so the
     * delete job removes it under the copy lock.
     */
    private function compareWithServer(string $server, TemplateCopies $copies): void
    {
        // Whole seconds, as the database keeps them. A copy that ends during the listing may be missing from it.
        $listedAt = now()->startOfSecond();
        $listed = explode("\n", $this->listContainers($server));
        $this->deleteUnnamedSandboxes($server, $listed);
        $names = array_unique(array_filter($listed, TemplateCopies::isCopyName(...)));
        $rows = SandboxTemplateCopy::query()->where('server', $server)->get(['id', 'container', 'source', 'status', 'ready_at']);

        foreach ($rows->where('status', TemplateCopyStatus::Ready)->whereNotIn('container', $listed) as $copy) {
            if ($copy->ready_at < $listedAt) {
                $copy->updateIfStatus(TemplateCopyStatus::Ready, ['status' => TemplateCopyStatus::Pending, 'last_attempt_at' => null, 'ready_at' => null]);
            }
        }

        $unknown = array_diff($names, $rows->pluck('container')->all());

        // A leftover's row has no source.
        $waiting = $rows->where('status', TemplateCopyStatus::Deleting)->where('source', '')->count();
        $room = max(0, self::LEFTOVER_MAX - $waiting);

        if (count($unknown) > $room && Cache::add("sandbox-server-leftover-limit:{$server}", true, now()->addDay())) {
            Log::channel('yak')->warning('A sandbox server lists more unknown template copies than Yak deletes at once', [
                'server' => $server,
                'limit' => self::LEFTOVER_MAX,
            ]);
        }

        foreach (array_slice($unknown, 0, $room) as $name) {
            $copies->retireLeftover($server, $name);
        }
    }

    /**
     * Deletes the sandboxes of threads and the warm ones that no row names on this server. The job checks that again
     * under the lock of the sandbox. A name has to be without a row for an hour, so no container younger than that goes:
     * the runner's own word for the age of a container is not asked.
     *
     * @param  list<string>  $listed
     */
    private function deleteUnnamedSandboxes(string $server, array $listed): void
    {
        $sandboxes = array_values(array_unique(array_filter($listed, static fn (string $name): bool => preg_match('/^yak-(thread-[1-9][0-9]{0,17}|warm-[a-z0-9-]{1,50})$/D', $name) === 1)));
        $key = "sandbox-server-unnamed:{$server}";
        $seen = (array) Cache::get($key, []);
        $unnamed = [];

        foreach (array_chunk($sandboxes, 500) as $names) {
            array_push($unnamed, ...array_diff(
                $names,
                Thread::query()->withoutGlobalScopes()->where('sandbox_host', $server)->whereIn('sandbox_container', $names)->pluck('sandbox_container')->all(),
                SandboxWarmup::query()->where('sandbox_host', $server)->whereIn('container', $names)->pluck('container')->all(),
            ));
        }

        $now = now()->getTimestamp();
        $firstSeen = [];

        foreach (array_slice($unnamed, 0, self::LEFTOVER_MAX) as $name) {
            $firstSeen[$name] = (int) ($seen[$name] ?? $now);

            if ($now - $firstSeen[$name] >= self::UNNAMED_MIN_SECONDS) {
                // The job tries for a day.
                if (Cache::add("sandbox-server-unnamed-queued:{$server}:{$name}", true, now()->addDay())) {
                    DeleteUnnamedSandboxJob::dispatch($server, $name);
                }

                unset($firstSeen[$name]);
            }
        }

        Cache::put($key, $firstSeen, now()->addDay());
    }

    /** Read as it arrives and stopped at the limit, so Symfony keeps no second copy. */
    private function listContainers(string $server): string
    {
        $output = '';
        $bytes = 0;

        $process = Process::timeout(self::LIST_SECONDS)->quietly()->start(
            ['incus', 'list', "{$server}:", '--format', 'csv', '--columns', 'n'],
            function (string $type, string $chunk) use ($server, &$output, &$bytes): void {
                $bytes += strlen($chunk);

                if ($bytes > self::LIST_MAX_BYTES) {
                    throw new RuntimeException("Listing the containers of {$server} gave more than " . self::LIST_MAX_BYTES . ' bytes.');
                }

                if ($type === 'out') {
                    $output .= $chunk;
                }
            },
        );

        try {
            $result = $process->wait();
        } catch (Throwable $failure) {
            $process->stop(0);

            throw $failure;
        }

        if (! $result->successful()) {
            throw new RuntimeException("Listing the containers of {$server} failed (exit {$result->exitCode()}).");
        }

        return $output;
    }
}
