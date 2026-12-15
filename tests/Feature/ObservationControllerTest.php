<?php

use App\Models\BranchDeployment;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ObservationQuery;
use App\Support\ObservationKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->actingAs(User::factory()->create());
});

test('observations page is accessible at /observations', function () {
    $this->get('/observations')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Observations/Index'));
});

test('lists observations newest first', function () {
    Observation::factory()->create(['summary' => 'older', 'created_at' => now()->subHour()]);
    Observation::factory()->create(['summary' => 'newer', 'created_at' => now()]);

    $this->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page
            ->has('observations.data', 2)
            ->where('observations.data.0.summary', 'newer')
            ->where('observations.data.1.summary', 'older'));
});

test('filters by outcome', function () {
    Observation::factory()->create(['summary' => 'acted on it']);
    Observation::factory()->declined()->create(['summary' => 'left it alone']);

    $this->get(route('observations', ['outcome' => 'declined']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('observations.data', 1)
            ->where('observations.data.0.summary', 'left it alone'));
});

test('filters by repository', function () {
    Observation::factory()->create(['repo' => 'acme/widgets', 'summary' => 'widgets']);
    Observation::factory()->create(['repo' => 'acme/gadgets', 'summary' => 'gadgets']);

    $this->get(route('observations', ['repo' => 'acme/gadgets']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('observations.data', 1)
            ->where('observations.data.0.summary', 'gadgets'));
});

test('links an observation to the task it produced', function () {
    $task = YakTask::factory()->pending()->create();
    Observation::factory()->create(['yak_task_id' => $task->id]);

    $this->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('observations.data.0.taskId', $task->id)
            ->where('observations.data.0.thread.url', route('threads.show', $task->thread()->first()))
            ->where('observations.data.0.thread.state', 'working'));
});

test('names each kind in a human label', function () {
    Observation::factory()->create(['kind' => 'flaky_test.existing_pr']);

    $this->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('observations.data.0.kindLabel', 'A pull request already fixes it'));
});

test('names each source in a human label', function () {
    Observation::factory()->create(['source' => 'sentry']);

    $this->get(route('observations'))
        ->assertInertia(fn (Assert $page) => $page
            ->where('observations.data.0.sourceLabel', 'Sentry'));
});

test('observations is served as a scroll/merge prop for infinite scroll', function () {
    Observation::factory()->count(51)->create();

    $version = $this->get(route('observations'), ['X-Inertia' => 'true'])->headers->get('X-Inertia-Version');

    $response = $this->get(route('observations', ['page' => 2]), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => $version,
        'X-Inertia-Partial-Data' => 'observations',
        'X-Inertia-Partial-Component' => 'Observations/Index',
    ])->assertOk()->json();

    expect($response['mergeProps'] ?? [])->toContain('observations.data')
        ->and($response['matchPropsOn'] ?? [])->toContain('observations.data.id')
        ->and($response['scrollProps']['observations'])->toMatchArray([
            'pageName' => 'page',
            'previousPage' => 1,
            'nextPage' => null,
            'currentPage' => 2,
        ])
        ->and($response['props']['observations']['data'])->toHaveCount(1);
});

test('an out of range page falls back to the first page instead of failing', function () {
    Observation::factory()->create(['summary' => 'only one']);

    $this->get('/observations?page=99999999999999999999')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('observations.data', 1));
});

/**
 * @return list<string> the titles of the rows that the filters leave
 */
function observationTitles(array $filters): array
{
    return array_column(test()->get(route('observations', $filters))->assertOk()->viewData('page')['props']['observations']['data'], 'title');
}

test('filters by source, reason and text, and takes only what is older than a moment', function () {
    $this->travelTo('2026-12-14 12:00:00');
    Observation::factory()->declined()->create(['source' => 'email', 'kind' => 'email.duplicate', 'summary' => 'Ignored email "Hello".', 'created_at' => now()->subDays(2)]);
    Observation::factory()->declined()->create(['source' => 'ci-failure', 'kind' => 'ci_failure.already_claimed', 'subject' => 'Lint']);
    Observation::factory()->declined()->create(['source' => 'ci-failure', 'kind' => 'ci_failure.different_causes', 'subject' => 'Build']);
    Observation::factory()->create(['subject' => 'Tests\\Feature\\MapTest']);

    expect(observationTitles(['source' => 'ci']))->toEqualCanonicalizing(['Lint is still failing', 'Build failed', 'MapTest is failing'])
        ->and(observationTitles(['reason' => 'already-on-it']))->toBe(['Lint is still failing', 'Email: Hello'])
        ->and(observationTitles(['reason' => 'no-such-reason']))->toBe([])
        ->and(observationTitles(['search' => 'maptest']))->toBe(['MapTest is failing'])
        ->and(observationTitles(['until' => '2026-12-14T00:00:00Z']))->toBe(['Email: Hello']);
});

test('opens the page when a filter in the address cannot be read', function () {
    Observation::factory()->create();

    $this->get(route('observations', ['until' => 'yesterday-ish', 'outcome' => 'nothing']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('observations.data', 1)->where('filters.until', ''));
});

test('sums up the last seven days for the repository that is picked, and filters on what came of the threads', function () {
    $merged = YakTask::factory()->create(['pr_url' => 'https://github.com/acme/widgets/pull/7', 'pr_merged_at' => now()]);
    $waiting = YakTask::factory()->awaitingClarification()->create();
    Observation::factory()->create(['yak_task_id' => $merged->id, 'subject' => 'Tests\\MergedTest']);
    Observation::factory()->create(['yak_task_id' => $waiting->id, 'subject' => 'Tests\\WaitingTest']);
    Observation::factory()->declined()->count(2)->create();
    Observation::factory()->declined()->create(['created_at' => now()->subDays(20)]);
    Observation::factory()->declined()->create(['repo' => 'acme/gadgets']);

    $this->get(route('observations', ['repo' => 'acme/widgets']))->assertInertia(fn (Assert $page) => $page
        ->where('week.acted', 2)
        ->where('week.declined', 2)
        ->where('week.reasons', [['reason' => 'a-pull-request-already-fixes-it', 'label' => 'A pull request already fixes it', 'count' => 2]])
        ->has('week.threads', 2));

    expect(observationTitles(['thread' => 'answer']))->toBe(['WaitingTest is failing'])
        ->and(observationTitles(['thread' => 'failed']))->toBe([]);
});

test('says nothing about a private thread to a person who cannot open it', function () {
    $thread = Thread::factory()->private()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'result_summary' => 'A secret finding.']);
    Observation::factory()->create(['yak_task_id' => $task->id]);

    $this->get(route('observations'))->assertDontSee('A secret finding.')->assertInertia(fn (Assert $page) => $page
        ->where('observations.data.0.thread', null)
        ->where('observations.data.0.taskId', null)
        ->where('week.threads', []));
});

test('shows the details of a private preview only to a person who can open its thread', function () {
    $thread = Thread::factory()->private()->create();
    $deployment = BranchDeployment::factory()->create([
        'branch_name' => 'feature/hidden-work',
        'yak_task_id' => YakTask::factory()->create(['thread_id' => $thread->id])->id,
    ]);
    Observation::factory()->declined()->create([
        'source' => 'preview-repair',
        'kind' => 'preview_repair.capped',
        'subject' => "deployment:{$deployment->id}",
        'summary' => 'The preview for feature/hidden-work failed.',
        'reference_url' => 'https://yak.test/deployments/hidden-link',
        'metadata' => ['branch' => 'feature/hidden-work', 'commit_sha' => 'abcdef0123456789', 'error' => 'hidden error'],
    ]);

    $this->get(route('observations'))
        ->assertDontSee('hidden-work')->assertDontSee('hidden-link')->assertDontSee('hidden error')->assertDontSee('abcdef012')
        ->assertInertia(fn (Assert $page) => $page
            ->where('observations.data.0.title', 'The preview failed.')
            ->where('observations.data.0.facts', []));
    $this->getJson('/api/app/v1/observations', phoneHeadersFor(User::factory()->create()))->assertOk()
        ->assertJsonPath('observations.0.summary', 'The preview failed.')
        ->assertJsonPath('observations.0.referenceUrl', null);
    $this->getJson('/api/app/v1/observations?search=hidden-work', phoneHeadersFor(User::factory()->create()))->assertOk()->assertJsonCount(0, 'observations');
    $this->actingAs(User::factory()->create())->get(route('observations', ['search' => 'hidden-work']))
        ->assertInertia(fn (Assert $page) => $page->has('observations.data', 0));

    $this->actingAs($thread->owner)->get(route('observations', ['search' => 'hidden-work']))
        ->assertInertia(fn (Assert $page) => $page->has('observations.data', 1));
    $this->actingAs($thread->owner)->get(route('observations'))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data.0.title', 'The preview of feature/hidden-work failed')
        ->where('observations.data.0.error', 'hidden error'));
});

test('reads the threads and previews of a page at once', function () {
    $queries = function (): int {
        $this->get(route('observations'))->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('observations'))->assertOk();

        return count(DB::getQueryLog());
    };
    $seed = function (): void {
        Observation::factory()->create(['yak_task_id' => YakTask::factory()->create()->id]);
        Observation::factory()->declined()->create(['source' => 'preview-repair', 'kind' => 'preview_repair.capped', 'subject' => 'deployment:' . BranchDeployment::factory()->create()->id]);
    };

    $seed();
    $one = $queries();
    $seed();
    $seed();

    expect($queries())->toBe($one);
});

test('every reason that an intake gives has words of its own', function (string $file, string $pattern, string $prefix) {
    preg_match_all($pattern, File::get(app_path($file)), $matches);

    expect($matches[1])->not->toBeEmpty();

    foreach (array_unique($matches[1]) as $reason) {
        expect(ObservationKind::named("{$prefix}.{$reason}")->why)->not->toBe('', "{$prefix}.{$reason}");
    }
})->with([
    'flaky scan' => ['Console/Commands/ScanCiCommand.php', "/'flaky_test\.([a-z_]+)'/", 'flaky_test'],
    'CI failures' => ['Jobs/HandleCiJobFailureJob.php', "/'ci_failure\.([a-z_]+)'/", 'ci_failure'],
    'CI qualification' => ['Services/CiFailure/CiFailureQualifier.php', "/false, '(?!single_branch)([a-z_]+)'/", 'ci_failure'],
    'previews' => ['Services/PreviewRepair/PreviewFailureReporter.php', "/'preview_repair\.([a-z_]+)'/", 'preview_repair'],
    'Sentry' => ['Channels/Sentry/WebhookController.php', "/'sentry\.([a-z_]+)',/", 'sentry'],
    'email' => ['Channels/Email/WebhookController.php', "/dropped\('([a-z_]+)'/", 'email'],
]);

test('a kind without words of its own still reads as a sentence, and its reason filters', function () {
    Observation::factory()->declined()->create(['source' => 'new-source', 'kind' => 'new_source.some_new_reason', 'summary' => 'Something new happened.']);

    $this->get(route('observations', ['reason' => 'some-new-reason']))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data.0.kindLabel', 'Some new reason')
        ->where('observations.data.0.sourceLabel', 'New source')
        ->where('observations.data.0.why', 'Something new happened.'));
});

test('tells what Yak saw', function (array $attributes, string $title, array $facts) {
    Observation::factory()->create($attributes);

    $row = $this->get(route('observations'))->viewData('page')['props']['observations']['data'][0];

    expect($row['title'])->toBe($title)
        ->and(array_map(fn (array $fact): string => implode(', ', $fact['values']), array_column($row['facts'], null, 'label')))->toBe($facts);
})->with([
    'a CI job with details' => [['source' => 'ci-failure', 'kind' => 'ci_failure.deferred_to_flaky_scan', 'subject' => 'Lint', 'metadata' => ['branch' => 'main', 'commit_sha' => 'abcdef0123456789', 'failed_step' => 'Run lint']], 'Lint failed on main', ['Branch' => 'main', 'Commit' => 'abcdef012', 'Step' => 'Run lint']],
    'a CI job recorded with its workflow' => [['source' => 'ci-failure', 'kind' => 'ci_failure.fork_run', 'subject' => '.github/workflows/ci.yml:Lint: PHP', 'reference_url' => 'https://github.com/acme/widgets/actions/runs/1'], 'Lint: PHP failed', ['Run' => 'View the run']],
    'several tests' => [['metadata' => ['test_classes' => ['Tests\\A\\MapTest', 'Tests\\B\\PinTest', 'Tests\\C\\TagTest']]], 'MapTest and 2 more tests are failing', ['Tests' => 'Tests\\A\\MapTest, Tests\\B\\PinTest, Tests\\C\\TagTest']],
    'a test name that the runner cut' => [['subject' => 'Tests\\Feature\\SignupAttributionT'], 'SignupAttributionT… is failing', ['Test' => 'Tests\\Feature\\SignupAttributionT']],
    'an email recorded without details' => [['source' => 'email', 'kind' => 'email.unknown_sender', 'summary' => 'Ignored email "Hello there" (unknown sender).'], 'Email: Hello there', []],
    'a preview that is gone' => [['source' => 'preview-repair', 'kind' => 'preview_repair.capped', 'subject' => 'deployment:999', 'summary' => 'The preview failed.'], 'The preview failed.', []],
    'a link that is not a web address' => [['subject' => 'Tests\\MapTest', 'reference_url' => 'javascript:alert(1)'], 'MapTest is failing', ['Test' => 'Tests\\MapTest']],
]);

test('takes the finding from the summary of the task as plain text', function (string $summary, ?string $finding) {
    $task = YakTask::factory()->success()->create(['result_summary' => $summary]);
    Observation::factory()->create(['yak_task_id' => $task->id]);

    $this->get(route('observations'))->assertInertia(fn (Assert $page) => $page->where('observations.data.0.thread.finding', $finding));
})->with([
    ["## Summary\n\nThe `map` test **waited** for a [tile](https://example.com) server. It now uses a fake.\n\n## Details\nMore.", 'The map test waited for a tile server. It now uses a fake.'],
    ["```\nraw output\n```\n\nFixed it.", 'Fixed it.'],
    [str_repeat('word ', 35) . 'ends. ' . 'and goes on for longer', trim(str_repeat('word ', 35)) . ' ends…'],
    ['', null],
]);

test('attaches the rows of no action on a thread to the row that opened it', function () {
    $task = YakTask::factory()->pending()->create();
    $parent = Observation::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()->subDay()]);
    $older = Observation::factory()->declined()->create(['yak_task_id' => $task->id, 'kind' => 'flaky_test.already_claimed', 'created_at' => now()->subHours(3)]);
    $newer = Observation::factory()->declined()->create(['yak_task_id' => $task->id, 'kind' => 'flaky_test.already_claimed', 'created_at' => now()->subHour(), 'reference_url' => 'https://github.com/acme/widgets/actions/runs/1']);
    $alone = Observation::factory()->declined()->create(['yak_task_id' => YakTask::factory()->create()->id, 'created_at' => now()->subHours(2)]);
    $before = Observation::factory()->declined()->create(['yak_task_id' => $task->id, 'created_at' => now()->subDays(2)]);

    $this->get(route('observations'))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data', fn ($data) => collect($data)->pluck('id')->all() === [$alone->id, $parent->id, $before->id])
        ->where('observations.data.1.followUps', fn ($followUps) => collect($followUps)->pluck('id')->all() === [$newer->id, $older->id])
        ->where('observations.data.1.followUps.0.kindLabel', 'Already on it')
        ->where('observations.data.1.followUps.0.referenceUrl', 'https://github.com/acme/widgets/actions/runs/1')
        ->where('observations.data.1.followUps.0.sourceGroup', 'ci')
        ->where('observations.data.0.followUps', []));
});

test('gives a row on an older page its follow-ups from the newer ones', function () {
    $task = YakTask::factory()->pending()->create();
    $parent = Observation::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()->subDays(3)]);
    Observation::factory()->count(ObservationQuery::PER_PAGE)->create(['created_at' => now()->subDay()]);
    Observation::factory()->declined()->create(['yak_task_id' => $task->id, 'created_at' => now()]);

    $this->get(route('observations', ['page' => 2]))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data.0.id', $parent->id)
        ->has('observations.data.0.followUps', 1));
    $this->get(route('observations'))->assertInertia(fn (Assert $page) => $page
        ->has('observations.data', ObservationQuery::PER_PAGE));
});

test('attaches a row of no action only to the latest opening of its thread, even when that opening is on another page', function () {
    $task = YakTask::factory()->pending()->create();
    $first = Observation::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()->subDays(5)]);
    Observation::factory()->count(ObservationQuery::PER_PAGE)->create(['created_at' => now()->subDays(3)]);
    $again = Observation::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()->subDay()]);
    $followUp = Observation::factory()->declined()->create(['yak_task_id' => $task->id, 'created_at' => now()]);

    $this->get(route('observations'))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data.0.id', $again->id)
        ->where('observations.data.0.followUps', fn ($followUps) => collect($followUps)->pluck('id')->all() === [$followUp->id]));
    $this->get(route('observations', ['page' => 2]))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data', fn ($data) => collect($data)->firstWhere('id', $first->id)['followUps'] === []));
});

test('keeps the rows of no action flat and shown once when searching', function () {
    $task = YakTask::factory()->pending()->create();
    $parent = Observation::factory()->create(['yak_task_id' => $task->id, 'subject' => 'Billing job', 'created_at' => now()->subDay()]);
    $followUp = Observation::factory()->declined()->create(['yak_task_id' => $task->id, 'subject' => 'Billing job']);

    $this->get(route('observations', ['search' => 'Billing']))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data', fn ($data) => collect($data)->pluck('id')->all() === [$followUp->id, $parent->id])
        ->where('observations.data.1.followUps', []));
});

test('sends the newest follow-ups of a row and how many there are in all', function () {
    $task = YakTask::factory()->pending()->create();
    $parent = Observation::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()->subDays(2)]);
    $followUps = collect(range(1, ObservationQuery::FOLLOW_UPS_PER_OPENING + 5))
        ->map(fn (int $minutes) => Observation::factory()->declined()->create(['yak_task_id' => $task->id, 'created_at' => now()->subMinutes($minutes)]));

    $this->get(route('observations'))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data.0.id', $parent->id)
        ->where('observations.data.0.followUpTotal', ObservationQuery::FOLLOW_UPS_PER_OPENING + 5)
        ->where('observations.data.0.followUps', fn ($sent) => collect($sent)->pluck('id')->all() === $followUps->take(ObservationQuery::FOLLOW_UPS_PER_OPENING)->pluck('id')->all()));
});

test('keeps the rows of no action flat when filtering to them', function () {
    $task = YakTask::factory()->pending()->create();
    Observation::factory()->create(['yak_task_id' => $task->id, 'created_at' => now()->subDay()]);
    $followUp = Observation::factory()->declined()->create(['yak_task_id' => $task->id]);

    $this->get(route('observations', ['outcome' => 'declined']))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data', fn ($data) => collect($data)->pluck('id')->all() === [$followUp->id])
        ->where('observations.data.0.followUps', []));
});

test('names the CI system of a CI row and the source after it', function () {
    Repository::factory()->create(['slug' => 'acme/widgets', 'ci_system' => 'github_actions']);
    Repository::factory()->create(['slug' => 'acme/drone', 'ci_system' => 'drone']);
    Observation::factory()->create(['repo' => 'acme/drone', 'created_at' => now()->subMinute()]);
    Observation::factory()->create(['repo' => 'acme/widgets']);
    Observation::factory()->create(['repo' => 'acme/widgets', 'source' => 'sentry', 'created_at' => now()->subMinutes(2)]);

    $this->get(route('observations'))->assertInertia(fn (Assert $page) => $page
        ->where('observations.data.0.ciSystem', 'github_actions')
        ->where('observations.data.0.sourceLabel', 'GitHub Actions')
        ->where('observations.data.1.ciSystem', 'drone')
        ->where('observations.data.1.sourceLabel', 'CI')
        ->where('observations.data.2.ciSystem', null)
        ->where('observations.data.2.sourceLabel', 'Sentry'));
});

test('reads the follow-ups and repositories of a page at once', function () {
    $queries = function (): int {
        $this->get(route('observations'))->assertOk();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('observations'))->assertOk();

        return count(DB::getQueryLog());
    };
    $seed = function (): void {
        $task = YakTask::factory()->create();
        Observation::factory()->create(['yak_task_id' => $task->id, 'repo' => Repository::factory()->create()->slug, 'created_at' => now()->subDay()]);
        Observation::factory()->declined()->create(['yak_task_id' => $task->id]);
    };

    $seed();
    $one = $queries();
    $seed();
    $seed();

    expect($queries())->toBe($one);
});
