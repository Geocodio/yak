<?php

namespace App\Services\Automations\Steps;

use App\Channels\GitHub\AppService;
use App\Models\Repository;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;

/**
 * The CI jobs of the newest commit on the default branch that took longer than a limit, slowest first.
 */
class CiTimingStep implements CodeStep
{
    public function __construct(private readonly AppService $github) {}

    public function name(): string
    {
        return 'ci_timing';
    }

    public function label(): string
    {
        return 'Slow CI jobs on the default branch';
    }

    public function defaults(): array
    {
        return ['slow_after_seconds' => 600, 'limit' => 5];
    }

    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array
    {
        $settings += $this->defaults();

        try {
            $runs = $this->github->listCheckRuns((int) config('yak.channels.github.installation_id'), (string) $repository->github_full_name, $repository->default_branch);
        } catch (RequestException|ConnectionException $exception) {
            $say("Could not read the CI jobs of {$repository->slug}: {$exception->getMessage()}");

            return [];
        }

        $slow = [];

        foreach ($runs as $run) {
            $seconds = $run['startedAt'] !== null && $run['completedAt'] !== null ? strtotime($run['completedAt']) - strtotime($run['startedAt']) : 0;

            if ($seconds > (int) $settings['slow_after_seconds']) {
                $slow[] = new WorkItem("ci-timing:{$repository->slug}:{$run['name']}", "{$run['name']} took " . intdiv($seconds, 60) . ' minutes', $run['url'], ['job' => $run['name'], 'seconds' => $seconds, 'conclusion' => $run['conclusion']]);
            }
        }

        usort($slow, fn (WorkItem $a, WorkItem $b): int => $b->facts['seconds'] <=> $a->facts['seconds']);

        return array_slice($slow, 0, max(1, (int) $settings['limit']));
    }
}
