<?php

namespace App\Console\Commands;

use App\Models\SandboxServer;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Sandboxes\TemplateCopies;
use App\Services\Sandboxes\TemplateCopyQueue;
use App\Services\SandboxPoolUsage;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

#[Signature('yak:sandbox-servers')]
#[Description('Keep the state of the sandbox servers and their template copies up to date')]
class SyncSandboxServersCommand extends Command
{
    private const int LIST_SECONDS = 30;

    private const int LEFTOVER_EVERY_SECONDS = 3600;

    /** A runner decides what it lists, so one run takes no more than this many names. */
    private const int LEFTOVER_MAX = 100;

    public function handle(SandboxServers $servers, TemplateCopyQueue $queue, TemplateCopies $copies, SandboxPoolUsage $pool): int
    {
        // The page reads it from the cache: a request starts no process.
        rescue(fn () => $pool->refreshCache());

        foreach ($queue->runners() as $server) {
            try {
                $this->keep($server, $servers, $copies);
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $queue->copiesEverywhere();
        $queue->deletesEverywhere();

        return self::SUCCESS;
    }

    private function keep(string $server, SandboxServers $servers, TemplateCopies $copies): void
    {
        $row = SandboxServer::query()->firstOrCreate(['name' => $server]);
        $answeredKey = "sandbox-server-answered:{$server}";
        $reading = $servers->reading($server);

        if ($reading === null) {
            if ($row->unreachable_since === null) {
                $answeredAt = Cache::get($answeredKey);
                $row->update(['unreachable_since' => is_int($answeredAt) ? now()->setTimestamp($answeredAt) : now()]);
            }

            return;
        }

        Cache::forever($answeredKey, $reading->at);

        if ($row->unreachable_since !== null) {
            $row->update(['unreachable_since' => null]);
        }

        if (Cache::add("sandbox-server-leftovers:{$server}", true, self::LEFTOVER_EVERY_SECONDS)) {
            $this->retireLeftovers($server, $copies);
        }
    }

    /** A container without a row gets one, so the delete job removes it under the copy lock. */
    private function retireLeftovers(string $server, TemplateCopies $copies): void
    {
        $result = Process::timeout(self::LIST_SECONDS)->run(['incus', 'list', "{$server}:", '--format', 'csv', '--columns', 'n']);

        if (! $result->successful()) {
            throw new RuntimeException("Listing the containers of {$server} failed (exit {$result->exitCode()}).");
        }

        $names = array_filter(explode("\n", $result->output()), TemplateCopies::isCopyName(...));

        foreach (array_slice($names, 0, self::LEFTOVER_MAX) as $name) {
            $copies->retireLeftover($server, $name);
        }
    }
}
