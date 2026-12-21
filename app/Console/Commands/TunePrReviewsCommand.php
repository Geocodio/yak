<?php

namespace App\Console\Commands;

use App\Enums\BuiltInAutomation;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\BuiltInStarter;
use App\Services\Automations\Steps\AutomationSteps;
use App\Services\Automations\Steps\ReviewFeedbackStep;
use App\Services\ResponsiblePersonResolver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:tune-pr-reviews {--dry-run : Say whether a run would start, without starting it}')]
#[Description('Start the weekly research task that suggests changes to the PR reviews from the last four weeks of feedback')]
class TunePrReviewsCommand extends Command
{
    public const SOURCE = 'tune-pr-reviews';

    public function handle(BuiltInAutomations $builtIns, ReviewFeedbackStep $step, BuiltInStarter $starter): int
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

        $said = [];
        $items = $step->items($repository, AutomationSteps::settingsFor($step->name(), []), (bool) $this->option('dry-run'), function (string $line) use (&$said): void {
            $said[] = $line;
        });

        if ($items === []) {
            $this->components->info(implode(' ', $said) ?: 'The steps found nothing to work on.');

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

        $item = $items[0];
        $resolver = app(ResponsiblePersonResolver::class);
        $task = $starter->start(
            BuiltInAutomation::TunePrReviews,
            $repository->slug,
            TaskMode::Research,
            $item->title,
            $item->key,
            $item->facts,
            $item->url,
            $resolver->resolveUser(null, null, $repository->slug),
            $resolver->resolve(null, null, $repository->slug),
        );

        if ($task === null) {
            $this->components->warn("No Claude account can run the work in {$repository->slug}.");

            return self::SUCCESS;
        }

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
