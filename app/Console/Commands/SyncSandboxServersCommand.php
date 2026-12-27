<?php

namespace App\Console\Commands;

use App\Enums\TemplateCopyStatus;
use App\Models\SandboxServer;
use App\Models\SandboxTemplateCopy;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateCopyQueue;
use App\Services\SandboxPoolUsage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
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

    public function handle(SandboxServers $servers, TemplateCopyQueue $queue, TemplateCopies $copies, SandboxPoolUsage $pool): int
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

        rescue(fn () => $queue->deletesEverywhere());
        rescue(fn () => $queue->copiesEverywhere());

        // Last: it waits on the runners, and nothing above needs it.
        foreach ($reachable as $server) {
            try {
                $this->scanForLeftovers($server, $copies);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return self::SUCCESS;
    }

    /** Writes down whether the server answers, and says whether it does. */
    private function keep(string $server, SandboxServers $servers): bool
    {
        $row = SandboxServer::query()->firstOrCreate(['name' => $server]);
        $answeredKey = SandboxServers::answeredKey($server);
        $reading = $servers->reading($server);

        if ($reading === null) {
            if ($row->unreachable_since === null) {
                $answeredAt = Cache::get($answeredKey);
                $row->update(['unreachable_since' => is_int($answeredAt) ? now()->setTimestamp($answeredAt) : now()]);
            }

            return false;
        }

        Cache::forever($answeredKey, $reading->at);

        if ($row->unreachable_since !== null) {
            $row->update(['unreachable_since' => null]);
        }

        return true;
    }

    private function scanForLeftovers(string $server, TemplateCopies $copies): void
    {
        $key = "sandbox-server-leftovers:{$server}";

        if (! Cache::add($key, true, self::LEFTOVER_EVERY_SECONDS)) {
            return;
        }

        try {
            $this->retireLeftovers($server, $copies);
        } catch (Throwable $failure) {
            Cache::put($key, true, self::LIST_RETRY_SECONDS);

            throw $failure;
        }
    }

    /** A container without a row gets one, so the delete job removes it under the copy lock. */
    private function retireLeftovers(string $server, TemplateCopies $copies): void
    {
        $names = array_unique(array_filter(explode("\n", $this->listContainers($server)), TemplateCopies::isCopyName(...)));
        $rows = SandboxTemplateCopy::query()->where('server', $server)->get(['container', 'source', 'status']);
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
