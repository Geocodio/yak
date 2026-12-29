<?php

namespace App\Jobs\Reviews;

use App\Contracts\AgentRunner;
use App\Facades\Prompts;
use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Models\User;
use App\Services\Reviews\App\ReviewCasePicking;
use App\Services\Reviews\App\ReviewCasePlan;
use App\Services\Reviews\App\ReviewCaseRunner;
use App\Services\Reviews\ReviewQuestionContext;
use App\Services\TaskLogger;
use App\Services\Telemetry\RunRecorder;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Lets Claude pick the cases of a pull request, then runs each one twice itself. A case that is wrong once is dropped:
 * what Claude says about its own plan counts for nothing here.
 *
 * @phpstan-import-type Plan from ReviewCasePlan
 * @phpstan-import-type ReviewCase from ReviewCasePlan
 */
class PickReviewCasesJob extends ReviewSandboxJob
{
    private const string PLAN = ReviewCaseRunner::DIRECTORY . '/plan.json';

    protected function work(AgentRunner $agent, RunRecorder $recorder, Repository $repository): string
    {
        $context = $this->context();
        $set = ReviewCaseSet::query()->find((int) ($context['set_id'] ?? 0)) ?? throw new RuntimeException('The pull request was closed.');
        $runner = app(ReviewCaseRunner::class);
        $app = $this->openSandbox($repository, $set->head_sha);
        $recorder->mark('sandbox_create');

        $runner->install($this->container);
        $url = $app['url'] ?? 'http://localhost';
        $runner->configure($this->container, $url);

        $this->runAgent($agent, $recorder, Prompts::render('tasks-review-cases', [
            'pullRequest' => app(ReviewQuestionContext::class)->of($set->user_id === null ? null : User::query()->find($set->user_id), $repository, $set->pr_number)['text'],
            'baseSha' => $set->base_sha,
            'planPath' => self::PLAN,
            'dataPath' => ReviewCaseRunner::DIRECTORY,
            'appUrl' => $app['url'],
            'appError' => $app['error'],
            'request' => $set->request,
            'earlierPlan' => $this->earlierPlan($set),
        ]));

        $json = $this->inWorkspace('head -c 300000 ' . self::PLAN, 20)->output();
        $plan = ReviewCasePlan::parse($json);

        if ($set->user_id !== null) {
            $plan['cases'] = array_slice($plan['cases'], 0, 1);
        }

        [$plan['cases'], $lastError] = $this->prove($runner, $plan, $url, hasApp: $app['url'] !== null);

        if ($plan['cases'] === []) {
            throw new RuntimeException($lastError ?? 'Yak found no case that shows this change.');
        }

        // The cases are right already, so a timeout below costs only the answers of the old code.
        $set->update(['plan' => $plan, 'status' => 'ready', 'error' => null]);
        app(ReviewCasePicking::class)->showIn($set);
        $set->update(['plan' => [...$plan, 'cases' => $this->withBefore($runner, $repository, $set, $plan)]]);

        return count($plan['cases']) . ' ' . Str::plural('case', count($plan['cases'])) . " for PR #{$set->pr_number}";
    }

    protected function ended(string $error): void
    {
        ReviewCaseSet::query()->whereKey((int) ($this->context()['set_id'] ?? 0))->where('status', 'picking')->update(['status' => 'failed', 'error' => Str::limit($error, 900)]);
    }

    /**
     * @param  Plan  $plan
     * @return array{list<ReviewCase>, string|null}
     */
    private function prove(ReviewCaseRunner $runner, array $plan, string $url, bool $hasApp): array
    {
        $right = [];
        $lastError = null;
        $saved = $runner->run($this->container, 'save', $url, $plan, null);

        if (! $saved['ok']) {
            return [[], $saved['error']];
        }

        foreach ($plan['cases'] as $case) {
            // The most important cases come first, and the ones that are right must be saved before the time is over.
            if ($right !== [] && $this->secondsLeft() < 2 * (int) config('yak.review_app.case_timeout_seconds') + 60) {
                TaskLogger::warning($this->task, 'No time was left to run every case', ['case' => $case['name']]);

                break;
            }

            $error = ! $hasApp && in_array($case['kind'], ['page', 'request'], true) ? 'The app does not run.' : null;
            $result = null;

            for ($time = 1; $time <= 2 && $error === null; $time++) {
                try {
                    $result = $runner->run($this->container, 'prove', $url, $plan, $case);
                    $error = $result['ok'] ? null : ($result['error'] ?? 'The case failed.');
                } catch (Throwable $exception) {
                    $error = $exception->getMessage();
                }
            }

            if ($error !== null || $result === null) {
                TaskLogger::info($this->task, 'Dropped a case that was not right twice', ['case' => $case['name'], 'error' => $error]);
                $lastError = "The case \"{$case['name']}\" was not right when Yak ran it: {$error}";

                continue;
            }

            $right[] = [...$case, 'after' => $result['output'] === null ? null : ['output' => $result['output'], 'exitCode' => $result['exitCode']]];
        }

        return [$right, $lastError];
    }

    /**
     * A page case has its "before" in the person's own copy of the base branch. The answer of a command is recorded here,
     * from a new sandbox with the same data and the old code.
     *
     * @param  Plan  $plan
     * @return list<ReviewCase>
     */
    private function withBefore(ReviewCaseRunner $runner, Repository $repository, ReviewCaseSet $set, array $plan): array
    {
        if (collect($plan['cases'])->every(fn (array $case): bool => $case['kind'] === 'page')) {
            return $plan['cases'];
        }

        if (! $this->hasTimeForCase()) {
            TaskLogger::warning($this->task, 'No time was left to run the old code, so the cases have no "before"');

            return $plan['cases'];
        }

        try {
            $app = $this->openSandbox($repository, $set->base_sha);
            $runner->install($this->container);
            $url = $app['url'] ?? 'http://localhost';
            $canSave = $this->hasTimeForCase() && $runner->run($this->container, 'save', $url, $plan, null)['ok'];
        } catch (Throwable $exception) {
            TaskLogger::warning($this->task, 'The old code did not start, so the cases have no "before"', ['error' => $exception->getMessage()]);

            return $plan['cases'];
        }

        return array_map(function (array $case) use ($runner, $plan, $url, $canSave, $app): array {
            if ($case['kind'] === 'page' || ! $canSave || ! $this->hasTimeForCase() || ($case['kind'] === 'request' && $app['url'] === null)) {
                return $case;
            }

            $result = rescue(fn () => $runner->run($this->container, 'prove', $url, $plan, $case, isBase: true), report: false);

            return $result === null || $result['output'] === null ? $case : [...$case, 'before' => ['output' => $result['output'], 'exitCode' => $result['exitCode']]];
        }, $plan['cases']);
    }

    /** @phpstan-impure The time that is left goes down between two calls. */
    private function hasTimeForCase(): bool
    {
        return $this->secondsLeft() >= (int) config('yak.review_app.case_timeout_seconds') + self::CLEANUP_SECONDS;
    }

    /** After new commits most cases still fit, and the names stay the same for the person who reads them. */
    private function earlierPlan(ReviewCaseSet $set): ?string
    {
        $plan = ReviewCaseSet::query()->where('repository_id', $set->repository_id)->where('pr_number', $set->pr_number)->whereNull('user_id')->where('status', 'ready')->whereKeyNot($set->id)->latest('id')->first()?->plan;

        return $plan === null ? null : (json_encode(['save' => $plan['save'], 'restore' => $plan['restore'], 'cases' => array_map(fn (array $case): array => array_diff_key($case, ['key' => 1, 'before' => 1, 'after' => 1]), $plan['cases'])], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: null);
    }
}
