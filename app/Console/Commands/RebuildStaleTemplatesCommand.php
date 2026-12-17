<?php

namespace App\Console\Commands;

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\IncusSandboxManager;
use App\Services\Threads\Repos\RepositoryTemplateDrift;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:rebuild-stale-templates {--max-running=2 : Setups allowed to run at once, counting ones already running}')]
#[Description('Rebuild repository templates built from an older yak-base, most recently used first, a few at a time')]
class RebuildStaleTemplatesCommand extends Command
{
    public function handle(IncusSandboxManager $sandbox, RepositoryTemplateDrift $drift): int
    {
        // Setups share the workers that run tasks and reviews, so only a few run at once; the schedule picks up the rest.
        // A setup that failed in the last hour may mean a broken yak-base; stop rather than tear down every template.
        $hasRecentFailure = YakTask::withoutGlobalScopes()
            ->where('mode', TaskMode::Setup)
            ->where('status', TaskStatus::Failed)
            ->where('updated_at', '>', now()->subHour())
            ->exists();

        if ($hasRecentFailure) {
            $this->components->warn('A setup failed in the last hour; not rebuilding templates.');

            return self::SUCCESS;
        }

        $running = YakTask::withoutGlobalScopes()
            ->where('mode', TaskMode::Setup)
            ->whereIn('status', TaskStatus::activeValues())
            ->count();
        $slots = max(0, (int) $this->option('max-running') - $running);

        if ($slots === 0) {
            return self::SUCCESS;
        }

        $stale = Repository::query()
            ->where('is_workspace', false)
            ->where('is_active', true)
            ->whereNotNull('sandbox_snapshot')
            ->where('sandbox_snapshot', '!=', '')
            ->orderByDesc(YakTask::withoutGlobalScopes()->selectRaw('max(created_at)')->whereColumn('tasks.repo', 'repositories.slug'))
            ->get()
            ->reject(fn (Repository $repository): bool => $sandbox->isTemplateUpToDate($repository) || $repository->inFlightSetupTask() !== null)
            ->take($slots);

        foreach ($stale as $repository) {
            $drift->invalidateAndSetUp($repository, $drift->reasonFor($repository));
            $this->components->info("Rebuilding the template of {$repository->slug}");
        }

        return self::SUCCESS;
    }
}
