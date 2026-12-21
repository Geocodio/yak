<?php

namespace App\Services\DeepReview;

use App\DataTransferObjects\DeepReviewPlan;
use App\Facades\Prompts;
use Illuminate\Support\Facades\View;

/**
 * Renders the deep review prompts: the lead's prompt, and the system prompt of
 * each read-only specialist that the lead dispatches.
 */
class DeepReviewPrompts
{
    public const DIFF_PATH = '/tmp/yak-deep-review/diff.patch';

    /**
     * One line per specialist, shown to the lead as the definition description.
     *
     * @var array<string, string>
     */
    private const DESCRIPTIONS = [
        'logic' => 'Hunts for wrong results: off-by-one, null and empty cases, wrong branches, swallowed errors, races, and bad state after a partial failure.',
        'security' => 'Hunts for missing authorization, dropped tenant scoping, mass assignment, injection, SSRF, and secrets in code or logs.',
        'performance' => 'Hunts for N+1 queries, unbounded loops and result sets, missing indexes, slow work on the request path, and calls without timeouts.',
        'deployment' => 'Hunts for what breaks during or after a deploy: migration order, missing config defaults, in-flight job payloads, cache formats, and CI or scheduler changes.',
        'data' => 'Hunts for migrations that lock or rewrite live tables, irreversible or destructive changes, unbatched backfills, and missing constraints.',
        'compatibility' => 'Hunts for callers and consumers the diff did not update: call sites of changed symbols, second code paths, and public API or payload changes.',
        'tests' => 'Judges whether the tests test the right things: tests that pass with the change reverted, assertions that cannot fail, and missing failure-path coverage.',
        'conventions' => 'Checks the change against the rules this repository holds itself to in its instruction files and surrounding code.',
    ];

    /**
     * @param  array<string, mixed>  $promptContext  The array RunYakReviewJob::buildPromptContext returns
     * @param  list<array{number: int, file: string, line: int, severity: string, category: string, body: string}>  $fastFindings
     */
    public static function leadPrompt(DeepReviewPlan $plan, array $promptContext, array $fastFindings, string $fastSummary, int $timeBudgetMinutes, int $stepLimit): string
    {
        $optionalWhen = [];
        foreach ($plan->optionalSpecialists as $optional) {
            $optionalWhen[$optional['name']] = (string) config("yak.pr_review.deep.specialists.{$optional['name']}.optional_when", '');
        }

        return Prompts::render('tasks-review-deep', array_merge([
            'reviewBase' => null,
            'linearTicket' => null,
            'repoAgentInstructions' => '',
            'pathExcludes' => [],
            'otherFiles' => [],
            'pullRequestBase' => null,
            'priorFindings' => [],
        ], $promptContext, [
            'plan' => $plan->toArray(),
            'fastFindings' => $fastFindings,
            'fastSummary' => $fastSummary,
            'diffPath' => self::DIFF_PATH,
            'optionalWhen' => array_filter($optionalWhen),
            'timeBudgetMinutes' => $timeBudgetMinutes,
            'stepLimit' => $stepLimit,
        ]));
    }

    /**
     * Each definition holds the pull request brief, so the lead's call only names the run.
     *
     * @param  array<string, mixed>  $promptContext
     * @param  list<array{number: int, file: string, line: int, severity: string, category: string, body: string}>  $fastFindings
     * @return array<string, array{description: string, prompt: string, model: string, tools: list<string>, maxTurns: int}>
     */
    public static function agents(DeepReviewPlan $plan, array $promptContext, array $fastFindings): array
    {
        $agents = [];

        foreach ([...$plan->specialists, ...$plan->optionalSpecialists] as $specialist) {
            $name = $specialist['name'];

            $agents["review-{$name}"] = [
                'description' => self::DESCRIPTIONS[$name] ?? "Reviews the pull request for {$name} defects.",
                'prompt' => trim(View::make("prompts.review-deep.specialists.{$name}", [
                    'specialist' => $name,
                    'diffPath' => self::DIFF_PATH,
                    'prTitle' => $promptContext['prTitle'] ?? '',
                    'prBody' => $promptContext['prBody'] ?? '',
                    'changedFiles' => $promptContext['changedFiles'] ?? [],
                    'fastFindings' => $fastFindings,
                    'reviewScope' => $promptContext['reviewScope'] ?? 'full',
                    'priorFindings' => $promptContext['priorFindings'] ?? [],
                    'pathExcludes' => $promptContext['pathExcludes'] ?? [],
                    'repoAgentInstructions' => $promptContext['repoAgentInstructions'] ?? '',
                ])->render()),
                'model' => $specialist['model'],
                'tools' => ['Read', 'Grep', 'Glob'],
                'maxTurns' => (int) config('yak.pr_review.deep.specialist_max_turns'),
            ];
        }

        return $agents;
    }
}
