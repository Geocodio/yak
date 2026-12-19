<?php

namespace App\Console\Commands;

use App\Enums\BuiltInAutomation;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\AgentJobDispatcher;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\BuiltInRuns;
use App\Services\ResponsiblePersonResolver;
use App\Services\TaskLogger;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:tune-pr-reviews {--dry-run : Say whether a run would start, without starting it}')]
#[Description('Start the weekly research task that suggests changes to the PR reviews from the last four weeks of feedback')]
class TunePrReviewsCommand extends Command
{
    public const SOURCE = 'tune-pr-reviews';

    public function handle(BuiltInAutomations $builtIns, AutomationStepGate $gate, AgentJobDispatcher $dispatcher): int
    {
        if (! $builtIns->isOn(BuiltInAutomation::TunePrReviews)) {
            $this->components->info('Tune PR reviews is turned off.');

            return self::SUCCESS;
        }

        $slugs = $builtIns->allowedSlugs(BuiltInAutomation::TunePrReviews);
        $repository = $this->hostRepository($slugs);

        if ($repository === null) {
            $this->components->info('No repository reviews pull requests here, so there is nothing to tune.');

            return self::SUCCESS;
        }

        $end = CarbonImmutable::now();
        $found = $gate->run($builtIns->row(BuiltInAutomation::TunePrReviews), $repository->slug, (bool) $this->option('dry-run'));

        if (! $found->shouldRun) {
            $this->components->info($found->say);

            return self::SUCCESS;
        }

        if (YakTask::query()->where('source', self::SOURCE)->whereIn('status', [TaskStatus::Pending, TaskStatus::Running])->exists()) {
            $this->components->info('The last run is still going.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->components->info("Would start a run in {$repository->slug}.");

            return self::SUCCESS;
        }

        $task = YakTask::create([
            'repo' => $repository->slug,
            'external_id' => 'tune-pr-reviews-' . $end->format('o-\WW'),
            'mode' => TaskMode::Research,
            'source' => self::SOURCE,
            'description' => 'Tune PR reviews',
            'context' => json_encode(['tune_pr_reviews' => true, 'window_end' => $end->toIso8601String()]),
            'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(null, null, $repository->slug),
        ]);

        TaskLogger::info($task, 'Task created', ['source' => self::SOURCE, 'repo' => $repository->slug]);
        app(BuiltInRuns::class)->started(BuiltInAutomation::TunePrReviews, $task);
        $dispatcher->dispatch($task, ResearchYakJob::class);

        $this->components->info("Started task #{$task->id} in {$repository->slug}.");

        return self::SUCCESS;
    }

    /**
     * The repository whose sandbox the run uses: the workspace when it is one of those the check works in, else the first.
     *
     * @param  list<string>  $slugs
     */
    private function hostRepository(array $slugs): ?Repository
    {
        $repositories = Repository::query()->whereIn('slug', $slugs)->orderByDesc('is_workspace')->orderBy('slug')->get();

        return $repositories->first();
    }
}
