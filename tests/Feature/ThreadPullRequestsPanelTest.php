<?php

use App\Enums\ThreadSource;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\ThreadPullRequestsPanel;

function panelFor(Thread $thread, ?User $viewer = null): array
{
    return app(ThreadPullRequestsPanel::class)->build($thread, $viewer);
}

it('names the other repositories in the blocked banner', function () {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'ci_status' => 'passing', 'merge_position' => 1]);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(2)->create(['repo' => 'acme/web', 'ci_status' => 'failing', 'merge_position' => 2]);

    expect(panelFor($thread)['banner']['body'])->toBe(
        'Fix it before merging in order. The other pull request does not depend on this CI job, but merging half of a change leaves the web and the api out of step.'
    );
});

it('falls back to the repositories when the blocked pair is not two', function () {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'ci_status' => 'failing', 'merge_position' => 1]);

    expect(panelFor($thread)['banner']['body'])->toContain('leaves the repositories out of step.');
});

it('lists what to expect from the repository roles and counts scratch files on context repos', function () {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/api']);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web']);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs']);
    ThreadDiffRepository::factory()->for(ThreadDiff::factory()->create(['thread_id' => $thread->id]), 'diff')->create(['repo' => 'acme/docs', 'files_count' => 3]);

    $panel = panelFor($thread);

    expect($panel['state'])->toBe('none')
        ->and($panel['expectations'])->toBe(['acme/api opens first', 'acme/web waits for it', 'acme/docs is read only'])
        ->and(collect($panel['withoutPullRequest'])->firstWhere('repo', 'acme/docs')['note'])
        ->toBe('No pull request. Yak left 3 scratch files there, and they go away with the sandbox.');
});

it('expects nothing of the workspace', function () {
    $thread = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->for($thread)->create(['repo' => Repository::WORKSPACE_SLUG]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web']);

    expect(panelFor($thread)['expectations'])->toBe(['acme/web opens first']);
});

it('omits the scratch sentence when a context repo has no files', function () {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs']);

    expect(panelFor($thread)['withoutPullRequest'][0]['note'])->toBe('No pull request.');
});

it('names who opened the pull request and offers the starter without a token to connect GitHub', function () {
    config(['yak.channels.github.app_bot_login' => 'yak-app[bot]']);
    $starter = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $starter->id]);
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'pull_request_author_login' => 'yak-app[bot]']);
    ThreadRepository::factory()->for($thread)->withPullRequest(2)->create(['repo' => 'acme/web', 'pull_request_author_login' => 'alice']);
    ThreadRepository::factory()->for($thread)->withPullRequest(3)->create(['repo' => 'acme/docs']);

    $rows = collect(panelFor($thread, $starter)['pullRequests'])->keyBy('repo');
    $others = collect(panelFor($thread, User::factory()->create())['pullRequests'])->keyBy('repo');

    expect($rows['acme/api'])->toMatchArray(['authorLogin' => 'yak-app[bot]', 'authorIsYak' => true, 'canConnectGitHub' => true])
        ->and($rows['acme/web'])->toMatchArray(['authorLogin' => 'alice', 'authorIsYak' => false, 'canConnectGitHub' => false])
        ->and($rows['acme/docs'])->toMatchArray(['authorLogin' => null, 'authorIsYak' => false, 'canConnectGitHub' => false])
        ->and($others['acme/api']['canConnectGitHub'])->toBeFalse();
});

it('offers no connect link once the starter has a token', function () {
    config(['yak.channels.github.app_bot_login' => 'yak-app[bot]']);
    $starter = User::factory()->withGitHub()->create(['github_access_token' => 'ghu_x']);
    $thread = Thread::factory()->create(['created_by_user_id' => $starter->id]);
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['pull_request_author_login' => 'yak-app[bot]']);

    expect(panelFor($thread, $starter)['pullRequests'][0]['canConnectGitHub'])->toBeFalse();
});

it('offers no connect link on an automation thread, even when the bot opened the pull request', function () {
    config(['yak.channels.github.app_bot_login' => 'yak-app[bot]']);
    $starter = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $starter->id, 'source' => ThreadSource::Automation]);
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['pull_request_author_login' => 'yak-app[bot]']);

    expect(panelFor($thread, $starter)['pullRequests'][0])->toMatchArray(['authorIsYak' => true, 'canConnectGitHub' => false]);
});

it('offers the people with a linked GitHub account as reviewers, without the viewer and without a GitHub call', function () {
    Http::preventStrayRequests();
    $viewer = User::factory()->create(['github_login' => 'me']);
    User::factory()->create(['name' => 'Bea', 'github_login' => 'bea', 'avatar_url' => 'https://example.test/bea.png']);
    User::factory()->create(['name' => 'Ana', 'github_login' => 'ana', 'avatar_url' => null]);
    User::factory()->create(['name' => 'Unlinked', 'github_login' => null]);
    $thread = Thread::factory()->create();

    expect(panelFor($thread, $viewer)['reviewerOptions'])->toBe([
        ['login' => 'ana', 'name' => 'Ana', 'avatarUrl' => null],
        ['login' => 'bea', 'name' => 'Bea', 'avatarUrl' => 'https://example.test/bea.png'],
    ]);
});

it('renders the related pull requests text and the title from their Markdown, without the heading', function () {
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->for($thread)->withPullRequest(1)->create(['repo' => 'acme/api', 'merge_position' => 1, 'pull_request_title' => 'Look up `353564` by ID']);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(2)->create(['repo' => 'acme/web', 'merge_position' => 2, 'pull_request_title' => 'Update __init__.py with [docs](https://example.com)']);

    $rows = panelFor($thread)['pullRequests'];

    expect($rows[0]['titleHtml'])->toBe('Look up <code>353564</code> by ID')
        ->and($rows[1]['titleHtml'])->toBe('Update __init__.py with [docs](https://example.com)')
        ->and($rows[0]['siblingBlock'])->toStartWith('### Related pull requests')
        ->and($rows[0]['siblingBlockHtml'])->not->toContain('Related pull requests')
        ->not->toContain('###')
        ->toContain('<ol>')
        ->toContain('<br>' . "\n" . 'Merge after');
});
