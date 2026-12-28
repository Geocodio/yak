<?php

use App\DataTransferObjects\ConfigFile;
use App\DataTransferObjects\ConfigSnapshot;
use App\Enums\BuiltInAutomation;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Http\Resources\OperationsPanelData;
use App\Jobs\Repositories\OpenReviewExcludesPullRequestJob;
use App\Jobs\Repositories\OpenReviewRulePullRequestJob;
use App\Jobs\ResearchYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\ActionRun;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\PrReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\RepositoryConfigFile;
use App\Models\ReviewTuningSuggestion;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\DirectMessageRecipients;
use App\Services\RepositoryConfigParser;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

function tuningFeedback(string $slug = 'acme/api'): void
{
    PrReview::factory()->create(['repo' => $slug, 'pr_number' => 42, 'pr_url' => "https://github.com/{$slug}/pull/42", 'submitted_at' => now()->subDays(6), 'created_at' => now()->subDays(6)]);
    PrTeammateReviewThread::factory()->create(['repo' => $slug, 'pr_number' => 42, 'pr_url' => "https://github.com/{$slug}/pull/42", 'review_state' => 'changes_requested', 'file_path' => 'app/A.php', 'line_number' => 4, 'commented_at' => now()->subDays(5)]);
}

describe('the weekly command', function () {
    beforeEach(function () {
        ClaudeAccount::factory()->system()->create(['is_default' => true]);
        Queue::fake();
        $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true]);
    });

    it('is on by default, a time trigger, and scheduled for Mondays at 08:00', function () {
        $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'yak:tune-pr-reviews'));

        expect(app(BuiltInAutomations::class)->isOn(BuiltInAutomation::TunePrReviews))->toBeTrue()
            ->and(BuiltInAutomation::TunePrReviews->value)->toBe('tune-pr-reviews')
            ->and(BuiltInAutomation::TunePrReviews->trigger()->value)->toBe('time')
            ->and($event?->expression)->toBe('0 8 * * 1');
    });

    it('starts a research task with the feedback of the last weeks', function () {
        tuningFeedback();

        $this->artisan('yak:tune-pr-reviews')->assertSuccessful();

        $task = YakTask::query()->where('source', 'tune-pr-reviews')->sole();
        expect($task->mode)->toBe(TaskMode::Research)
            ->and($task->repo)->toBe('acme/api')
            ->and(json_decode((string) $task->context, true))->toMatchArray(['tune_pr_reviews' => true])
            ->and(AutomationRun::query()->sole()->automation->built_in)->toBe('tune-pr-reviews');
        Queue::assertPushed(ResearchYakJob::class);
    });

    it('starts from the item of its step, for the person responsible for the repository', function () {
        tuningFeedback();
        $owner = User::factory()->create();
        $this->repository->update(['default_responsible_user_id' => $owner->id]);

        $this->artisan('yak:tune-pr-reviews')->assertSuccessful();

        $task = YakTask::query()->where('source', 'tune-pr-reviews')->sole();
        expect($task->external_id)->toBe('tune-pr-reviews-' . now()->format('o-\\WW'))
            ->and($task->responsible_user_id)->toBe($owner->id)
            ->and(json_decode((string) $task->context, true))->toHaveKeys(['tune_pr_reviews', 'window_end', 'weeks']);
    });

    it('does nothing while the switch is off', function () {
        tuningFeedback();
        app(BuiltInAutomations::class)->switch(BuiltInAutomation::TunePrReviews, false);

        $this->artisan('yak:tune-pr-reviews')->assertSuccessful();

        expect(YakTask::query()->where('source', 'tune-pr-reviews')->count())->toBe(0);
        Queue::assertNothingPushed();
    });

    it('does nothing for a repository left out of the allow list', function () {
        tuningFeedback();
        app(BuiltInAutomations::class)->exclude(BuiltInAutomation::TunePrReviews, ['acme/api']);

        $this->artisan('yak:tune-pr-reviews')->assertSuccessful();

        expect(YakTask::query()->where('source', 'tune-pr-reviews')->count())->toBe(0);
    });

    it('does not run in a week without feedback, nor while the last run is still going', function () {
        $this->artisan('yak:tune-pr-reviews')->assertSuccessful();
        expect(YakTask::query()->where('source', 'tune-pr-reviews')->count())->toBe(0);

        tuningFeedback();
        YakTask::factory()->create(['source' => 'tune-pr-reviews', 'status' => TaskStatus::Running]);
        $this->artisan('yak:tune-pr-reviews')->assertSuccessful();

        expect(YakTask::query()->where('source', 'tune-pr-reviews')->count())->toBe(1);
    });

    it('says what it would do on a dry run, and does it not', function () {
        tuningFeedback();

        $this->artisan('yak:tune-pr-reviews', ['--dry-run' => true])->expectsOutputToContain('Would start a run in acme/api')->assertSuccessful();

        expect(YakTask::query()->where('source', 'tune-pr-reviews')->count())->toBe(0);
    });

    it('is switched off like the other built-in jobs, by an admin', function () {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->patch(route('automations.built-in.update', 'tune-pr-reviews'), ['on' => false])->assertRedirect();

        expect(app(BuiltInAutomations::class)->isOn(BuiltInAutomation::TunePrReviews))->toBeFalse();
    });
});

describe('the run', function () {
    beforeEach(function () {
        Storage::fake('local');
        Storage::fake('artifacts');
        Queue::fake();
    });

    /**
     * @return array{shell: FakeSandboxManager, staged: object}
     */
    function stagingShell(): array
    {
        $staged = new stdClass;
        $staged->input = null;
        $shell = new class($staged) extends FakeSandboxManager
        {
            public function __construct(private object $staged) {}

            public function run(string $containerName, string $command, ?int $timeout = null, bool $asRoot = false, ?string $input = null, ?callable $output = null, array $env = []): ProcessResult
            {
                if (str_contains($command, 'review-tuning')) {
                    $this->staged->input = $input;
                }

                return parent::run($containerName, $command, $timeout, $asRoot, $input, $output);
            }
        };

        return ['shell' => $shell, 'staged' => $staged];
    }

    it('writes the feedback file into the sandbox, runs on Opus, and keeps the suggestions with one digest for the admins', function () {
        tuningFeedback();
        ['shell' => $shell, 'staged' => $staged] = stagingShell();
        $answer = "```json\n" . json_encode(['suggestions' => [['scope' => 'global', 'kind' => 'tier', 'title' => 'Raise the threshold', 'why' => 'Why (miss:1).', 'evidence' => ['miss:1'], 'change' => ['values' => ['large_change_lines' => 1500]]], ['scope' => 'global', 'kind' => 'tier', 'title' => 'Broken', 'why' => '', 'evidence' => [], 'change' => []]]]) . "\n```";

        $task = researchTurn($answer, ['source' => 'tune-pr-reviews', 'context' => json_encode(['tune_pr_reviews' => true, 'window_end' => now()->toIso8601String()])], ['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true], $shell);

        $file = json_decode((string) $staged->input, true);
        expect($file)->toHaveKeys(['window', 'ratings', 'wont_fix', 'withdrawn', 'proof_outcomes', 'rounds_per_pull_request', 'misses', 'applied', 'current'])
            ->and($file['misses'])->toHaveCount(1)
            ->and(Thread::query()->where('id', $task->thread_id)->value('model'))->toBe('opus')
            ->and(ReviewTuningSuggestion::query()->pluck('title')->all())->toBe(['Raise the threshold'])
            ->and($task->result_summary)->toContain('Kept 1 suggestion(s)');
        Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::TuningSuggestions && str_contains($job->message, '1 new suggestion') && str_contains($job->message, 'tab=suggestions'));
        expect(Queue::pushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::TuningSuggestions))->toHaveCount(1);
    });

    it('says an unreadable answer was not kept, and tells nobody', function () {
        tuningFeedback();

        $task = researchTurn('I could not find any pattern.', ['source' => 'tune-pr-reviews', 'context' => json_encode(['tune_pr_reviews' => true, 'window_end' => now()->toIso8601String()])], ['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true], stagingShell()['shell']);

        expect(ReviewTuningSuggestion::query()->count())->toBe(0)->and($task->result_summary)->toContain('No suggestions were kept');
        Queue::assertNotPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->type === NotificationType::TuningSuggestions);
    });
});

describe('the digest and the badge', function () {
    beforeEach(function () {
        $this->admin = User::factory()->create(['is_admin' => true, 'direct_messages_enabled' => true]);
        $this->quietAdmin = User::factory()->create(['is_admin' => true, 'direct_messages_enabled' => false]);
        $this->member = User::factory()->create(['is_admin' => false, 'direct_messages_enabled' => true]);
    });

    it('goes as a direct message to the admins who have direct messages on', function () {
        $task = YakTask::factory()->create(['source' => 'tune-pr-reviews']);
        $recipients = app(DirectMessageRecipients::class);

        expect(collect($recipients->for($task, NotificationType::TuningSuggestions))->pluck('id')->all())->toContain($this->admin->id)->not->toContain($this->quietAdmin->id, $this->member->id)
            ->and($recipients->for(YakTask::factory()->create(['source' => 'slack']), NotificationType::TuningSuggestions))->toBe([]);
    });

    it('counts the suggestions waiting, for an admin only', function () {
        ReviewTuningSuggestion::factory()->count(2)->create();
        ReviewTuningSuggestion::factory()->create(['state' => 'dismissed']);
        ReviewTuningSuggestion::factory()->applied()->create();

        expect(OperationsPanelData::for($this->admin)['tuningSuggestions'])->toBe(2)
            ->and(OperationsPanelData::for($this->member)['tuningSuggestions'])->toBe(0)
            ->and(OperationsPanelData::for()['tuningSuggestions'])->toBe(0);

        $this->actingAs($this->admin)->get(route('pr-reviews'))->assertInertia(fn (Assert $page) => $page->where('operationsPanel.tuningSuggestions', 2));
        $this->actingAs($this->member)->get(route('pr-reviews'))->assertInertia(fn (Assert $page) => $page->where('operationsPanel.tuningSuggestions', 0));
    });
});

describe('path filters a file sets', function () {
    beforeEach(function () {
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true, 'is_active' => true, 'default_branch' => 'main']);
        bindConfigSnapshot(new ConfigSnapshot('read', 'abc', now()->toImmutable(), null, ['config.yml' => new ConfigFile('config.yml', ['version' => 1, 'ci' => 'none', 'review' => ['enabled' => true, 'exclude_paths' => ['vendor/**']]], null, 'abc', null, null, null)]));
        $this->suggestion = ReviewTuningSuggestion::factory()->pathExcludes()->create();
    });

    it('is not changed by Apply but offered as a pull request', function () {
        $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.apply', $this->suggestion))->assertSessionHas('error');

        expect($this->repository->refresh()->pr_review_path_excludes)->toBeNull();

        PrReview::factory()->create();
        $this->get(route('pr-reviews', ['tab' => 'suggestions']))->assertInertia(fn (Assert $page) => $page->where('tuning.suggestions.0.isLockedByFile', true));
    });

    it('queues the pull request without calling GitHub on the request', function () {
        Queue::fake();
        Http::preventStrayRequests();

        $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.open-pull-request', $this->suggestion))->assertRedirect();

        Queue::assertPushed(OpenReviewExcludesPullRequestJob::class, fn ($job): bool => $job->suggestionId === $this->suggestion->id && $job->userId === $this->admin->id);
        expect($this->suggestion->refresh()->state)->toBe('new');
    });

    it('opens the pull request with the old and new patterns, and then counts as applied', function () {
        fakeGithubConfigPullRequestApi();
        $run = ActionRun::factory()->create(['subject_type' => $this->repository->getMorphClass(), 'subject_id' => $this->repository->id, 'kind' => OpenReviewExcludesPullRequestJob::kindFor($this->suggestion)]);

        (new OpenReviewExcludesPullRequestJob($run->id, $this->suggestion->id, $this->admin->id))->handle();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls') && $request['head'] === 'yak/review-excludes' && str_contains($request['body'], 'clients/generated/**'));
        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/git/blobs')) {
                return false;
            }
            $parsed = (new RepositoryConfigParser)->parse('config.yml', $request['content']);

            return $parsed['errors'] === [] && $parsed['data']['review']['exclude_paths'] === ['vendor/**', 'clients/generated/**'];
        });
        expect($run->refresh()->status)->toBe('done')
            ->and($run->result['url'])->toBe('https://github.com/acme/api/pull/12')
            ->and($this->suggestion->refresh()->state)->toBe('applied')
            ->and($this->suggestion->applied_by_user_id)->toBe($this->admin->id);
    });

    it('refuses a pull request for a repository whose filters the file does not set', function () {
        bindConfigSnapshot(new ConfigSnapshot('read', 'abc', now()->toImmutable(), null, ['config.yml' => new ConfigFile('config.yml', ['version' => 1], null, 'abc', null, null, null)]));
        Queue::fake();

        $this->actingAs($this->admin)->post(route('pr-reviews.suggestions.open-pull-request', $this->suggestion))->assertSessionHas('error');

        Queue::assertNothingPushed();
    });
});

describe('a prompt suggestion for one repository', function () {
    beforeEach(function () {
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'is_active' => true, 'default_branch' => 'main', 'agent_instructions' => 'Use Pest.']);
        $this->suggestion = ReviewTuningSuggestion::factory()->prompt()->create(['scope' => 'acme/api', 'title' => 'Skip nits', 'change' => ['prompt' => 'tasks-review', 'edits' => [['find' => 'Be thorough.', 'replace' => 'Be thorough. Skip style nits.']]]]);
        $this->run = ActionRun::factory()->create(['subject_type' => $this->repository->getMorphClass(), 'subject_id' => $this->repository->id, 'kind' => OpenReviewRulePullRequestJob::kindFor($this->suggestion)]);
        $this->openPullRequest = fn () => (new OpenReviewRulePullRequestJob($this->run->id, $this->suggestion->id, $this->admin->id))->handle();
        $this->assertWritten = fn (string $content) => Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs') && $request['content'] === $content);
    });

    it('shows the rule and queues the pull request without calling GitHub on the request', function () {
        Queue::fake();
        Http::preventStrayRequests();
        $this->run->delete();

        $this->actingAs($this->admin)->get(route('pr-reviews', ['tab' => 'suggestions']))->assertInertia(fn (Assert $page) => $page
            ->where('tuning.suggestions.0.repositoryRule', 'add')
            ->where('tuning.suggestions.0.copiesInstructions', true)
            ->where('tuning.suggestions.0.diff', [['label' => 'New rule in .yak/AGENTS.md', 'before' => null, 'after' => '- **Skip nits.** Skip style nits.']]));
        $this->post(route('pr-reviews.suggestions.open-pull-request', $this->suggestion))->assertRedirect();

        Queue::assertPushed(OpenReviewRulePullRequestJob::class, fn ($job): bool => $job->suggestionId === $this->suggestion->id && $job->userId === $this->admin->id);
        $this->get(route('pr-reviews', ['tab' => 'suggestions']))->assertInertia(fn (Assert $page) => $page->where('tuning.suggestions.0.pullRequest.status', 'pending'));
    });

    it('starts a new file with the instructions saved in Yak, and links the pull request once applied', function () {
        fakeGithubConfigPullRequestApi(overrides: ['api.github.com/repos/acme/api/contents/*' => Http::response(['message' => 'Not Found'], 404)]);

        ($this->openPullRequest)();

        ($this->assertWritten)("Use Pest.\n\n## Pull request reviews\n\n- **Skip nits.** Skip style nits.\n");
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls') && str_contains($request['body'], 'starts with a copy of them'));
        expect($this->run->refresh()->status)->toBe('done')->and($this->suggestion->refresh()->state)->toBe('applied');
        // The daily prune deletes finished runs after a month.
        $this->run->delete();
        $this->actingAs($this->admin)->get(route('pr-reviews', ['tab' => 'suggestions']))->assertInertia(fn (Assert $page) => $page->where('tuning.applied.0.pullRequestUrl', 'https://github.com/acme/api/pull/12'));
    });

    it('adds the rule on top of the pull request that is already open', function () {
        fakeGithubConfigPullRequestApi(overrides: [
            'api.github.com/repos/acme/api/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/acme/api/pull/7', 'body' => 'First rule.']]),
            'api.github.com/repos/acme/api/pulls/7' => Http::response(['number' => 7]),
            'api.github.com/repos/acme/api/contents/.yak/AGENTS.md?ref=yak%2Freview-rules' => Http::response("## Pull request reviews\n\n- First.\n\n## Tests\n\n- Use Pest.\n"),
            'api.github.com/repos/acme/api/branches/yak%2Freview-rules' => Http::response(['commit' => ['sha' => 'branch-head', 'commit' => ['tree' => ['sha' => 'tree']]]]),
        ]);

        ($this->openPullRequest)();

        ($this->assertWritten)("## Pull request reviews\n\n- **Skip nits.** Skip style nits.\n- First.\n\n## Tests\n\n- Use Pest.\n");
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/commits') && $request['parents'] === ['branch-head']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && str_ends_with($request->url(), '/pulls/7') && str_starts_with($request['body'], 'First rule.') && str_contains($request['body'], 'Skip style nits.'));
        expect($this->run->refresh()->result['url'])->toBe('https://github.com/acme/api/pull/7');
    });

    it('undoes a rule by taking it out of the file, and marks the first suggestion reverted', function (string $file, string $expected) {
        $undo = ReviewTuningSuggestion::factory()->prompt()->create(['scope' => 'acme/api', 'title' => 'Undo it', 'reverts_suggestion_id' => $this->suggestion->id, 'change' => ['prompt' => 'tasks-review', 'edits' => [['find' => 'Be thorough. Skip style nits.', 'replace' => 'Be thorough.']]]]);
        $this->suggestion->update(['state' => 'applied', 'pull_request_url' => 'https://github.com/acme/api/pull/3']);
        $this->run->update(['kind' => OpenReviewRulePullRequestJob::kindFor($undo)]);
        fakeGithubConfigPullRequestApi(overrides: ['api.github.com/repos/acme/api/contents/*' => Http::response($file)]);

        (new OpenReviewRulePullRequestJob($this->run->id, $undo->id, $this->admin->id))->handle();

        ($this->assertWritten)($expected);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls') && str_contains($request['body'], '**Removed:**'));
        expect($undo->refresh()->state)->toBe('applied')->and($this->suggestion->refresh()->state)->toBe('reverted');
    })->with([
        'the only rule' => ["Use Pest.\n\n## Pull request reviews\n\n- **Skip nits.** Skip style nits.\n", "Use Pest.\n"],
        'one of two rules' => ["## Pull request reviews\n\n- **Skip nits.** Skip style nits.\n- Other.\n\n## Tests\n", "## Pull request reviews\n\n- Other.\n\n## Tests\n"],
        'the only rule before another section' => ["## Pull request reviews\n\n- **Skip nits.** Skip style nits.\n\n## Tests\n", "## Tests\n"],
    ]);

    it('refuses to undo a rule that someone edited in the file', function (string $line) {
        $undo = ReviewTuningSuggestion::factory()->prompt()->create(['scope' => 'acme/api', 'reverts_suggestion_id' => $this->suggestion->id]);
        $this->suggestion->update(['state' => 'applied', 'pull_request_url' => 'https://github.com/acme/api/pull/3']);
        fakeGithubConfigPullRequestApi(overrides: ['api.github.com/repos/acme/api/contents/*' => Http::response("## Pull request reviews\n\n{$line}\n")]);

        (new OpenReviewRulePullRequestJob($this->run->id, $undo->id, $this->admin->id))->handle();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs'));
        expect($this->run->refresh()->message)->toContain('Someone edited this rule')
            ->and($undo->refresh()->state)->toBe('new')
            ->and($this->suggestion->refresh()->state)->toBe('applied');
    })->with([
        'text added at the end' => ['- **Skip nits.** Skip style nits. Always.'],
        'text changed' => ['- **Skip nits.** Skip all nits.'],
    ]);

    it('settles an undo without a pull request when the rule is gone already', function () {
        $undo = ReviewTuningSuggestion::factory()->prompt()->create(['scope' => 'acme/api', 'reverts_suggestion_id' => $this->suggestion->id]);
        $this->suggestion->update(['state' => 'applied', 'pull_request_url' => 'https://github.com/acme/api/pull/3']);
        fakeGithubConfigPullRequestApi(overrides: ['api.github.com/repos/acme/api/contents/*' => Http::response("Use Pest.\n")]);

        (new OpenReviewRulePullRequestJob($this->run->id, $undo->id, $this->admin->id))->handle();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls') && $request->method() === 'POST');
        expect($undo->refresh()->state)->toBe('applied')->and($this->run->refresh()->status)->toBe('done');
    });

    it('offers the undo of a rule as a pull request, and an undo of a change to the prompt itself in the editor', function (?string $pullRequestUrl, ?string $repositoryRule) {
        $this->suggestion->update(['state' => 'applied', 'pull_request_url' => $pullRequestUrl]);
        ReviewTuningSuggestion::factory()->prompt()->create(['scope' => 'acme/api', 'reverts_suggestion_id' => $this->suggestion->id]);

        $this->actingAs($this->admin)->get(route('pr-reviews', ['tab' => 'suggestions']))->assertInertia(fn (Assert $page) => $page->where('tuning.suggestions.0.repositoryRule', $repositoryRule));
    })->with([['https://github.com/acme/api/pull/3', 'remove'], [null, null]]);

    it('does not write the rule again after a try that failed halfway', function () {
        fakeGithubConfigPullRequestApi(overrides: [
            'api.github.com/repos/acme/api/pulls?*' => Http::response([['number' => 7, 'html_url' => 'https://github.com/acme/api/pull/7', 'body' => 'First rule.']]),
            'api.github.com/repos/acme/api/pulls/7' => Http::response(['number' => 7]),
            'api.github.com/repos/acme/api/contents/*' => Http::response("## Pull request reviews\n\n- **Skip nits.** Skip style nits.\n"),
        ]);

        ($this->openPullRequest)();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs'));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PATCH' && str_contains($request['body'], 'Skip style nits.'));
        expect($this->suggestion->refresh()->state)->toBe('applied');
    });

    it('goes back to the queue while another rule for the repository is written', function () {
        $job = (new OpenReviewRulePullRequestJob($this->run->id, $this->suggestion->id, $this->admin->id))->withFakeQueueInteractions();
        [$middleware] = $job->middleware();
        $lock = Cache::lock($middleware->getLockKey($job), 60);
        $lock->get();

        $middleware->handle($job, fn () => $job->handle());
        $job->assertReleased(3);
        expect($this->run->refresh()->status)->toBe('pending');

        $lock->release();
        fakeGithubConfigPullRequestApi(overrides: ['api.github.com/repos/acme/api/contents/*' => Http::response(['message' => 'Not Found'], 404)]);
        $middleware->handle($job, fn () => $job->handle());
        expect($this->run->refresh()->status)->toBe('done');
    });

    it('writes nothing and keeps the suggestion when the file cannot be read or gets too long', function (Closure $file, string $message) {
        fakeGithubConfigPullRequestApi(overrides: ['api.github.com/repos/acme/api/contents/*' => $file()]);

        ($this->openPullRequest)();

        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/git/blobs'));
        expect($this->run->refresh()->status)->toBe('failed')
            ->and($this->run->message)->toContain($message)
            ->and($this->suggestion->refresh()->state)->toBe('new');
    })->with([
        'GitHub is down' => [fn () => Http::response('', 500), 'Something went wrong'],
        'too long' => [fn () => Http::response(str_repeat('x', 9990)), 'Shorten the file first'],
    ]);
});

it('works in the repositories whose .yak/config.yml turns reviews on, over the database column', function () {
    $fromFile = Repository::factory()->create(['slug' => 'acme/file-on', 'is_active' => true, 'pr_review_enabled' => false]);
    $offInFile = Repository::factory()->create(['slug' => 'acme/file-off', 'is_active' => true, 'pr_review_enabled' => true]);
    Repository::factory()->create(['slug' => 'acme/column-on', 'is_active' => true, 'pr_review_enabled' => true]);
    RepositoryConfigFile::create(['repository_id' => $fromFile->id, 'name' => 'config.yml', 'data' => ['review' => ['enabled' => true]]]);
    RepositoryConfigFile::create(['repository_id' => $offInFile->id, 'name' => 'config.yml', 'data' => ['review' => ['enabled' => false]]]);

    expect(app(BuiltInAutomations::class)->allowedSlugs(BuiltInAutomation::TunePrReviews))->toBe(['acme/column-on', 'acme/file-on']);
});
