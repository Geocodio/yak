<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadSource;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;

function tasksG1Panel(Thread $thread, ?User $viewer = null): array
{
    return app(ThreadPullRequestsPanel::class)->build($thread, $viewer);
}

it('names the two repositories that would fall out of step in the blocked banner', function () {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'ci_status' => 'passing', 'merge_position' => 1]);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(2)->create(['repo' => 'acme/web', 'ci_status' => 'failing', 'merge_position' => 2]);

    expect(tasksG1Panel($thread))->state->toBe('blocked')
        ->and(tasksG1Panel($thread)['banner'])->toBe(['title' => 'Blocked: CI is failing in acme/web', 'body' => 'Fix it before merging in order. The other pull request does not depend on this CI job, but merging half of a change leaves the web and the api out of step.', 'tone' => 'danger']);
});

it('falls back to the repositories when the blocked pair is not two', function () {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'ci_status' => 'failing', 'merge_position' => 1]);

    expect(tasksG1Panel($thread)['banner']['body'])->toContain('leaves the repositories out of step.');
});

it('lists what to expect from each repository and counts the scratch files of a context one', function () {
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->for($thread)->create(['repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/api']);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web']);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs']);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/more']);
    ThreadDiffRepository::factory()->for(ThreadDiff::factory()->create(['thread_id' => $thread->id]), 'diff')->create(['repo' => 'acme/docs', 'files_count' => 3]);

    $panel = tasksG1Panel($thread);
    $notes = array_column($panel['withoutPullRequest'], 'note', 'repo');

    expect($panel['expectations'])->toBe(['acme/api opens first', 'acme/web waits for it', 'acme/docs is read only', 'acme/more is read only'])
        ->and($notes['acme/docs'])->toBe('No pull request. Yak left 3 scratch files there, and they go away with the sandbox.')
        ->and($notes['acme/more'])->toBe('No pull request.');
});

it('says who opened each pull request and offers the starter without a token to connect GitHub', function (string $case) {
    config(['yak.channels.github.app_bot_login' => 'yak-app[bot]']);
    $starter = $case === 'with a token' ? User::factory()->withGitHub()->create(['github_access_token' => 'ghu_x']) : User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $starter->id] + ($case === 'automation' ? ['source' => ThreadSource::Automation] : []));
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'pull_request_author_login' => 'yak-app[bot]']);
    ThreadRepository::factory()->for($thread)->withPullRequest(2)->create(['repo' => 'acme/web', 'pull_request_author_login' => 'alice']);
    ThreadRepository::factory()->for($thread)->withPullRequest(3)->create(['repo' => 'acme/docs']);

    $rows = collect(tasksG1Panel($thread, $case === 'someone else' ? User::factory()->create() : $starter)['pullRequests'])->keyBy('repo');

    expect($rows['acme/api'])->toMatchArray(['authorLogin' => 'yak-app[bot]', 'authorIsYak' => true, 'canConnectGitHub' => $case === 'starter'])
        ->and($rows['acme/web'])->toMatchArray(['authorLogin' => 'alice', 'authorIsYak' => false, 'canConnectGitHub' => false])
        ->and($rows['acme/docs'])->toMatchArray(['authorLogin' => null, 'authorIsYak' => false, 'canConnectGitHub' => false]);
})->with(['starter', 'someone else', 'with a token', 'automation']);

it('offers the linked people as reviewers, without the viewer and without a GitHub call', function () {
    Http::preventStrayRequests();
    $viewer = User::factory()->create(['github_login' => 'me']);
    User::factory()->create(['name' => 'Bea', 'github_login' => 'bea', 'avatar_url' => 'https://example.test/bea.png']);
    User::factory()->create(['name' => 'Ana', 'github_login' => 'ana', 'avatar_url' => null]);
    User::factory()->create(['name' => 'Unlinked', 'github_login' => null]);

    expect(tasksG1Panel(Thread::factory()->create(), $viewer)['reviewerOptions'])->toBe([
        ['login' => 'ana', 'name' => 'Ana', 'avatarUrl' => null],
        ['login' => 'bea', 'name' => 'Bea', 'avatarUrl' => 'https://example.test/bea.png'],
    ]);
});

it('offers a person who cannot open the repository neither as reviewer nor to drive or ask for a fix', function () {
    askGitHubWhoOpensRepositories();
    $repository = Repository::factory()->create(['slug' => 'acme/api']);
    [$writer, $colleague, $outsider] = User::factory()->count(3)->withGitHub()->create()->all();
    letOpen($repository, RepositoryPermission::Write, $writer, $colleague);
    $thread = Thread::factory()->create(['repo' => 'acme/api', 'created_by_user_id' => $writer->id]);
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'ci_status' => 'failing']);

    $panel = tasksG1Panel($thread, $writer);
    $refused = tasksG1Panel($thread, $outsider);

    expect(array_column($panel['reviewerOptions'], 'login'))->toBe([$colleague->github_login])
        ->and($panel['canDrive'])->toBeTrue()
        ->and($panel['pullRequests'][0]['canAskToFix'])->toBeTrue()
        ->and($refused['canDrive'])->toBeFalse()
        ->and($refused['pullRequests'][0]['canAskToFix'] ?? false)->toBeFalse();
});

it('renders the title and the related pull requests text from their Markdown, without the heading', function () {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'merge_position' => 1, 'pull_request_title' => 'Look up `353564` by ID']);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(2)->create(['repo' => 'acme/web', 'merge_position' => 2, 'pull_request_title' => 'Update __init__.py with [docs](https://example.com)']);

    $rows = tasksG1Panel($thread)['pullRequests'];

    expect($rows[0]['titleHtml'])->toBe('Look up <code>353564</code> by ID')
        ->and($rows[1]['titleHtml'])->toBe('Update __init__.py with [docs](https://example.com)')
        ->and($rows[0]['siblingBlock'])->toStartWith('### Related pull requests')
        ->and($rows[0]['siblingBlockHtml'])->toContain('<ol>')
        ->toContain('<br>' . "\n" . 'Merge after')
        ->not->toContain('Related pull requests')
        ->not->toContain('###');
});
