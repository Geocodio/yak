<?php

use App\Enums\AutomationTrigger;
use App\Enums\BuiltInAutomation;
use App\Services\Threads\RunawayGuard;

it('has a built-in job for every source that Yak starts by itself', function (): void {
    expect(array_column(BuiltInAutomation::cases(), 'value'))->toEqualCanonicalizing(RunawayGuard::SELF_STARTED_SOURCES)
        ->toEqualCanonicalizing(['sentry', 'flaky-test', 'ci-failure', 'preview-repair', 'tune-pr-reviews']);
});

it('ships each job with its name, trigger, steps and limits', function (BuiltInAutomation $builtIn, string $label, AutomationTrigger $trigger, string $when, string $step, array $guardrails): void {
    expect($builtIn->label())->toBe($label)
        ->and($builtIn->trigger())->toBe($trigger)
        ->and($builtIn->triggerText())->toBe($when)
        ->and($builtIn->defaultSteps())->toBe([['step' => $step, 'settings' => []]])
        ->and($builtIn->defaultGuardrails())->toBe($guardrails)
        ->and($builtIn->defaultOutcomes())->toBe(['threads' => 'by_itself'])
        ->and($builtIn->may())->toHaveCount(3);
})->with([
    'CI failures' => [BuiltInAutomation::CiFailures, 'Fix CI failures', AutomationTrigger::Call, 'When the default branch fails, or several branches fail for one cause', 'ci_failures', ['open_at_once' => 3]],
    'flaky tests' => [BuiltInAutomation::FlakyTests, 'Fix flaky tests', AutomationTrigger::Time, 'Every 2 hours, from the CI logs', 'flaky_tests', []],
    'Sentry' => [BuiltInAutomation::SentryIssues, 'Fix new Sentry issues', AutomationTrigger::Call, 'When a Sentry issue in a linked project passes the threshold', 'sentry_issues', []],
    'previews' => [BuiltInAutomation::PreviewRepairs, 'Repair broken previews', AutomationTrigger::Call, 'When a preview does not start', 'preview_failed', ['runs_per_day' => 3]],
    'review tuning' => [BuiltInAutomation::TunePrReviews, 'Tune Yak checks', AutomationTrigger::Time, 'Mondays at 8:00 AM, from the last four weeks of Yak checks', 'review_feedback', []],
]);
