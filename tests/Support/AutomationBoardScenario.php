<?php

namespace Tests\Support;

use App\Enums\AutomationEffectKind;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Enums\ThreadKind;
use App\Enums\ThreadStatus;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationEffect;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationReading;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\AutomationVersion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The automations that the board page tests and the saved pages are made of. One method per state the server builds.
 */
class AutomationBoardScenario
{
    /**
     * Turned on a minute ago: no run, no memory, no number recorded.
     */
    public static function fresh(User $owner): Automation
    {
        Repository::factory()->create(['slug' => 'acme/geocodio']);
        $automation = Automation::factory()->active()->create([
            'name' => 'Trim CI run-time',
            'prompt' => 'Find the slowest part of CI and make it faster. One idea per thread.',
            'schedule' => ['every' => 'weekday', 'at' => '06:00'],
            'repository' => 'acme/geocodio',
            'repositories' => ['acme/geocodio'],
            'created_by_user_id' => $owner->id,
            'tell_user_ids' => [$owner->id],
        ]);
        self::version($automation, 1, $owner, 'Made from the description.');

        return $automation;
    }

    /**
     * Two weeks of work in two repositories: eleven runs, a check in code, memory edited by runs and a person, threads with pull requests,
     * drafts and a suggestion waiting, a ledger, and a number that fell.
     */
    public static function fortnight(User $owner, ?User $other = null): Automation
    {
        Repository::factory()->create(['slug' => 'acme/geocodio', 'automation_pr_budget' => 8]);
        Repository::factory()->create(['slug' => 'acme/atlas', 'automation_pr_budget' => 2]);
        $automation = Automation::factory()->active()->create([
            'name' => 'Trim CI run-time',
            'prompt' => 'Find the slowest part of CI and make it faster. One idea per thread. Measure before and after.',
            'schedule' => ['every' => 'weekday', 'at' => '06:00'],
            'repository' => 'acme/geocodio',
            'repository_mode' => 'list',
            'repositories' => ['acme/geocodio', 'acme/atlas'],
            'repository_notes' => ['acme/atlas' => 'Leave the browser tests alone.'],
            'start_mode' => 'draft',
            'outcomes' => ['close_own_threads' => 'by_itself', 'mockup_threads' => 'draft'],
            'steps' => [['step' => 'ci_timing', 'settings' => ['slower_percent' => 10]]],
            'guardrails' => ['open_at_once' => 6],
            'allowed_writes' => ['github.add_label'],
            'created_by_user_id' => $owner->id,
            'tell_user_ids' => array_values(array_filter([$owner->id, $other?->id])),
            'model' => 'opus',
            'effort' => 'high',
        ]);
        $first = self::version($automation, 1, $owner, 'Made from the description.');
        self::version($automation, 2, $owner, null, ['start_mode' => 'by_itself']);
        $current = self::version($automation, 3, $owner, null, ['start_mode' => 'draft']);
        $automation->forceFill(['current_version_id' => $current->id, 'consented_version_id' => $first->id])->save();

        $baseline = AutomationMemoryVersion::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/geocodio', 'number' => 1, 'content' => "# Trim CI run-time\n\n## Tried\n- Cache vendor/: idea\n", 'created_at' => now()->subDays(14)]);
        $cache = AutomationMemoryVersion::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/geocodio', 'number' => 2, 'content' => "# Trim CI run-time\n\n## Tried\n- Cache vendor/: #801 merged, 38s faster\n", 'created_at' => now()->subDays(10)]);
        $edit = AutomationMemoryVersion::factory()->create(['automation_id' => $automation->id, 'repository' => 'acme/geocodio', 'number' => 3, 'content' => "# Trim CI run-time\n\n## Don't\n- Touch docker/, infra owns the CI images\n\n## Tried\n- Cache vendor/: #801 merged, 38s faster\n", 'created_by_user_id' => $owner->id, 'created_at' => now()->subDays(6)]);

        $kinds = ['result', 'quiet', 'result', 'result', 'skipped', 'result', 'result', 'skipped', 'failed', 'result', 'result'];
        $runs = [];

        foreach ($kinds as $index => $kind) {
            $at = CarbonImmutable::now()->subDays(14 - $index)->setTime(6, 0);
            $runs[] = AutomationRun::factory()->create([
                'automation_id' => $automation->id,
                'state' => AutomationRunState::from($kind),
                'headline' => match ($kind) {
                    'result' => 'Found a way to cut CI time',
                    'skipped' => 'No job got slower and no idea was waiting',
                    'failed' => 'GitHub answered 502 while reading CI timing',
                    default => 'Nothing to report',
                },
                'repository' => 'acme/geocodio',
                'automation_version_id' => $current->id,
                'memory_version_seen_id' => $index === 2 ? $baseline->id : null,
                'memory_version_saved_id' => $index === 2 ? $cache->id : null,
                'started_at' => $at,
                'finished_at' => $at->addMinutes(12),
                'created_at' => $at,
            ]);
        }

        $merged = self::startedThread($runs[2], 'cache-vendor', 'Cache vendor/ by composer.lock hash', ThreadKind::Implement, 801, 'merged', CarbonImmutable::now()->subDays(11));
        self::startedThread($runs[3], 'test-bundle', 'Build the test bundle once', ThreadKind::Implement, 806, 'merged', CarbonImmutable::now()->subDays(9));
        self::startedThread($runs[5], 'shard-browser', 'Shard browser tests 3 ways', ThreadKind::Implement, 812, 'closed', CarbonImmutable::now()->subDays(7));
        self::startedThread($runs[9], 'lint-tsc', 'Run lint and tsc in their own job', ThreadKind::Implement, 829, 'open', CarbonImmutable::now()->subDays(2));
        self::startedThread($runs[9], 'phpstan-runner', 'Would a larger runner pay off for phpstan?', ThreadKind::Research, null, null, CarbonImmutable::now()->subDays(2), false);

        AutomationDraft::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $runs[10]->id, 'title' => 'Skip browser tests for docs-only changes', 'key' => 'ci-path-filters', 'payload' => ['what' => 'About a third of pull requests touch neither code nor tests.'], 'expires_at' => now()->addDays(5)]);
        AutomationDraft::factory()->skipped('The runner is shared.')->create(['automation_id' => $automation->id, 'automation_run_id' => $runs[9]->id, 'title' => 'Try a larger runner', 'key' => 'ci-runner']);
        AutomationSuggestion::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $runs[10]->id, 'setting' => 'runs_per_day', 'from' => [4], 'to' => [6], 'why' => 'It stopped three times at the limit this week.', 'evidence' => 'Runs of Feb 25, Feb 27 and Mar 1.']);
        AutomationEffect::factory()->undoable()->create(['automation_id' => $automation->id, 'automation_run_id' => $runs[9]->id, 'kind' => AutomationEffectKind::LabelAdded, 'subject_type' => 'pull_request', 'subject_ref' => 'acme/geocodio#829', 'detail' => ['summary' => 'Labelled ci-speed'], 'created_at' => now()->subDays(2)]);
        AutomationEffect::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $runs[2]->id, 'kind' => AutomationEffectKind::ThreadStarted, 'subject_type' => 'thread', 'subject_ref' => $merged->public_id, 'created_at' => now()->subDays(12)]);

        foreach ([860.0, 858.0, 820.0, 819.0, 810.0, 756.0, 753.0, 705.0, 605.0, 604.0, 605.0] as $index => $seconds) {
            AutomationReading::factory()->create(['automation_id' => $automation->id, 'automation_run_id' => $runs[$index]->id, 'repository' => 'acme/geocodio', 'name' => 'CI run-time', 'value' => $seconds, 'unit' => 's', 'created_at' => now()->subDays(14 - $index)->setTime(6, 5)]);
        }

        return $automation;
    }

    /**
     * A run is waiting for an answer: its question, a started thread and a draft, and the editor of its memory locked.
     */
    public static function waitingForAnswer(User $owner): Automation
    {
        $automation = self::fortnight($owner);
        $thread = Thread::factory()->create(['title' => 'Trim CI run-time, acme/geocodio', 'repo' => 'acme/geocodio']);
        AutomationRun::factory()->create([
            'automation_id' => $automation->id,
            'state' => AutomationRunState::Running,
            'headline' => 'Browser shard 2 is still the long pole. May I try splitting it again, even though an earlier try flaked?',
            'repository' => 'acme/geocodio',
            'thread_id' => $thread->id,
            'asked_at' => now()->subHours(3),
            'automation_version_id' => $automation->current_version_id,
            'started_at' => now()->subHours(3),
            'created_at' => now()->subHours(3),
        ]);
        AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Running, 'repository' => 'acme/geocodio', 'started_at' => now()->subMinutes(4), 'created_at' => now()->subMinutes(4)]);

        return $automation;
    }

    /**
     * Turned itself off because nobody looked at its work.
     */
    public static function paused(User $owner): Automation
    {
        $automation = self::fortnight($owner);
        $automation->forceFill(['is_active' => false, 'next_run_at' => null, 'paused_reason' => 'Nobody looked at its work for 14 days.'])->save();

        return $automation;
    }

    /**
     * A job Yak ships, on the same page: no owner, and its description instead of a sentence.
     */
    public static function builtIn(): Automation
    {
        Repository::factory()->create(['slug' => 'acme/geocodio']);
        $automation = Automation::factory()->active()->create([
            'name' => 'Fix flaky tests',
            'prompt' => 'Find tests that failed on the default branch in the last two days and open a pull request with the fix.',
            'built_in' => 'flaky-test',
            'schedule' => ['every' => 'hour', 'at' => '00:00'],
            'repository' => null,
            'repository_mode' => 'all',
            'repositories' => [],
            'steps' => [['step' => 'flaky_tests', 'settings' => []]],
            'created_by_user_id' => null,
            'start_mode' => 'by_itself',
        ]);
        self::version($automation, 1, null, 'Yak\'s version.');
        AutomationRun::factory()->quiet()->create(['automation_id' => $automation->id, 'repository' => 'acme/geocodio', 'headline' => 'Nothing flaked', 'created_at' => now()->subHours(3)]);

        return $automation;
    }

    /**
     * @param  array<string, mixed>  $extra  what differs from the card of the automation in this version
     */
    public static function version(Automation $automation, int $number, ?User $by, ?string $note = null, array $extra = []): AutomationVersion
    {
        $card = ['name' => $automation->name, 'prompt' => $automation->prompt, 'trigger' => $automation->trigger instanceof AutomationTrigger ? $automation->trigger->value : $automation->trigger, 'start_mode' => $automation->start_mode->value, ...$extra];
        $version = AutomationVersion::factory()->number($number)->create([
            'automation_id' => $automation->id,
            'card' => $card,
            'card_hash' => sha1((string) json_encode($card)),
            'created_by_user_id' => $by?->id,
            'note' => $note,
            'created_at' => CarbonImmutable::now()->subDays(20 - $number),
        ]);
        $automation->forceFill(['current_version_id' => $version->id])->save();

        return $version;
    }

    private static function startedThread(AutomationRun $run, string $key, string $title, ThreadKind $kind, ?int $pullRequest, ?string $state, CarbonInterface $at, bool $isOpen = true): Thread
    {
        $thread = Thread::factory()->create(['title' => $title, 'repo' => 'acme/geocodio', 'kind' => $kind, 'started_by_run_id' => $run->id, 'automation_key' => $key, 'status' => $isOpen && $state !== 'merged' ? ThreadStatus::Open : ThreadStatus::Closed]);

        if ($pullRequest !== null) {
            ThreadRepository::factory()->withPullRequest($pullRequest, $state ?? 'open')->create(['thread_id' => $thread->id, 'repo' => 'acme/geocodio', 'pull_request_title' => $title, 'created_at' => $at, 'pull_request_closed_at' => $state === 'open' ? null : $at->copy()->addDay()]);
        }

        return $thread;
    }
}
