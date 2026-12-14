<?php

use App\Jobs\RunYakJob;
use App\Models\ClaudeAccount;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDraft;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestDescription\OwnedPullRequest;
use App\Services\Walkthroughs\WalkthroughTurn;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 42);
    GitHubInstallationToken::query()->create(['installation_id' => 42, 'token' => 'ghs_x', 'expires_at' => now()->addHour()]);
    Queue::fake();
    $this->user = User::factory()->create();
    $this->account = ClaudeAccount::factory()->create(['owner_user_id' => $this->user->id]);
    Repository::factory()->create(['slug' => 'acme/website', 'default_branch' => 'main']);
});

function existingPullRequest(array $overrides = []): array
{
    return array_replace_recursive([
        'number' => 482,
        'title' => 'Add a pricing table',
        'html_url' => 'https://github.com/acme/website/pull/482',
        'state' => 'open',
        'draft' => true,
        'created_at' => '2026-12-01T10:00:00Z',
        'head' => ['ref' => 'pricing-table', 'sha' => str_repeat('a', 40), 'repo' => ['full_name' => 'acme/website']],
        'base' => ['ref' => 'main', 'repo' => ['full_name' => 'acme/website']],
    ], $overrides);
}

function startOnExistingWork(array $input): TestResponse
{
    return test()->actingAs(test()->user)->post(route('threads.store'), ['repo' => 'acme/website', 'mode' => 'fix', 'description' => 'Finish the table', 'claude_account_id' => test()->account->id, ...$input]);
}

it('makes a pull request the thread\'s own', function () {
    // Nothing is done yet, so there is nothing to show in a walkthrough.
    $this->mock(WalkthroughTurn::class)->shouldNotReceive('startAfterPullRequest');
    Http::fake(['api.github.com/repos/acme/website/pulls/482' => Http::response(existingPullRequest())]);

    startOnExistingWork(['pull_request' => 482])->assertSessionHasNoErrors()->assertRedirect();

    $thread = Thread::query()->latest('id')->firstOrFail();
    $task = YakTask::query()->where('thread_id', $thread->id)->sole();
    $row = $thread->primaryRepository;

    expect($thread->branch)->toBe('pricing-table')
        ->and($thread->builds_on_existing_branch)->toBeTrue()
        ->and($thread->started_from_pull_request)->toBe(482)
        ->and($task->branch_name)->toBe('pricing-table')
        ->and($task->pr_url)->toBe('https://github.com/acme/website/pull/482')
        ->and($task->targets_external_pr)->toBeFalsy()
        ->and($row->branch)->toBe('pricing-table')
        ->and($row->pull_request_number)->toBe(482)
        ->and($row->pull_request_state)->toBe('open')
        ->and($row->pull_request_is_draft)->toBeTrue();
    Queue::assertPushed(RunYakJob::class, 1);

    // Yak works on it, but a person wrote its description.
    expect(OwnedPullRequest::find('acme/website', 482))->toBeNull()
        ->and(YakPromptBuilder::taskPrompt($task))->toContain('pull request #482')->toContain('`pricing-table`')->toContain('never amend, rebase, reset or force-push');
});

it('continues a branch without a pull request', function () {
    Http::fake([
        'api.github.com/repos/acme/website/branches/*' => Http::response(['commit' => ['sha' => str_repeat('b', 40)]]),
        'api.github.com/repos/acme/website/pulls?*' => Http::response([]),
    ]);

    startOnExistingWork(['branch' => 'try/new-footer'])->assertSessionHasNoErrors();

    $thread = Thread::query()->latest('id')->firstOrFail();
    expect($thread->branch)->toBe('try/new-footer')
        ->and($thread->builds_on_existing_branch)->toBeTrue()
        ->and($thread->started_from_pull_request)->toBeNull()
        ->and($thread->primaryRepository->pull_request_number)->toBeNull();
});

it('takes the open pull request of a branch', function () {
    Http::fake([
        'api.github.com/repos/acme/website/branches/*' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/website/pulls?*' => Http::response([existingPullRequest()]),
    ]);

    startOnExistingWork(['branch' => 'pricing-table'])->assertSessionHasNoErrors();

    expect(Thread::query()->latest('id')->firstOrFail()->started_from_pull_request)->toBe(482);
});

it('refuses a branch when GitHub does not answer about its pull request', function () {
    Http::fake([
        'api.github.com/repos/acme/website/branches/*' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/website/pulls?*' => Http::response([], 500),
    ]);

    startOnExistingWork(['branch' => 'pricing-table'])->assertSessionHasErrors(['branch' => 'GitHub did not answer. Try again in a moment.']);

    expect(Thread::query()->count())->toBe(0);
});

it('refuses a pull request that Yak cannot continue', function (array $pullRequest, int $status, string $message) {
    Http::fake(['api.github.com/repos/acme/website/pulls/482' => Http::response($pullRequest, $status)]);

    startOnExistingWork(['pull_request' => 482])->assertSessionHasErrors(['pull_request' => $message]);

    expect(Thread::query()->count())->toBe(0);
})->with([
    'closed' => [fn () => existingPullRequest(['state' => 'closed']), 200, 'Pull request #482 is not open.'],
    'from a fork' => [fn () => existingPullRequest(['head' => ['repo' => ['full_name' => 'someone/website']]]), 200, 'Pull request #482 comes from a fork, and Yak cannot push to a fork.'],
    'from the default branch' => [fn () => existingPullRequest(['head' => ['ref' => 'main']]), 200, 'Yak does not push to main. Start from a new branch instead.'],
    'with an unsafe branch' => [fn () => existingPullRequest(['head' => ['ref' => 'a;curl$(x)']]), 200, 'Yak cannot use the branch name a;curl$(x). It may only have letters, numbers, dots, dashes, underscores and slashes.'],
    'unknown' => [[], 404, 'Pull request #482 does not exist in acme/website.'],
    'when GitHub fails' => [[], 500, 'GitHub did not answer. Try again in a moment.'],
]);

it('refuses a branch that is not on GitHub and a branch beside a pull request', function () {
    Http::fake(['api.github.com/repos/acme/website/branches/*' => Http::response([], 404)]);

    startOnExistingWork(['branch' => 'gone'])->assertSessionHasErrors(['branch' => 'The branch gone does not exist in acme/website.']);
    startOnExistingWork(['branch' => 'main'])->assertSessionHasErrors('branch');
    startOnExistingWork(['branch' => 'x', 'pull_request' => 1])->assertSessionHasErrors('branch');

    expect(Thread::query()->count())->toBe(0);
});

it('gives the feedback on the pull request to the thread that was started from it', function () {
    Http::fake(['api.github.com/repos/acme/website/pulls/482' => Http::response(existingPullRequest())]);
    $guest = YakTask::factory()->create(['repo' => 'acme/website', 'pr_url' => 'https://github.com/acme/website/pull/482', 'pr_number' => 482, 'targets_external_pr' => true]);
    expect(YakTask::followUpRootForPr($guest->pr_url)?->id)->toBe($guest->id);

    startOnExistingWork(['pull_request' => 482]);

    expect(YakTask::followUpRootForPr($guest->pr_url)?->thread_id)->toBe(Thread::query()->latest('id')->value('id'));
});

it('puts the text of the start screen below the reply a person was writing', function () {
    $thread = Thread::factory()->create();
    ThreadDraft::put($this->user, $thread, 'Half a reply');

    $this->actingAs($this->user)->putJson(route('threads.draft.update', $thread), ['body' => 'Finish the table', 'append' => true])->assertNoContent();

    expect(ThreadDraft::bodyFor($this->user, $thread))->toBe("Half a reply\n\nFinish the table");
});
