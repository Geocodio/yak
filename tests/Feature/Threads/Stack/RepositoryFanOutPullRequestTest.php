<?php

use App\Actions\RecordPullRequestOutcome;
use App\DataTransferObjects\YakToolCall;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryRole;
use App\Enums\ThreadStatus;
use App\Jobs\Threads\CloseEndedThreadJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\FollowUpPendingComment;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Providers\ChannelServiceProvider;
use App\Services\Stacks\StackListing;
use App\Services\Stacks\StackToolRouter;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\PullRequests\SiblingBlock;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake()->except([ProcessWebhookJob::class, CloseEndedThreadJob::class]);

    foreach (['acme-api' => 'acme/api', 'acme-web' => 'acme/web', 'acme-docs' => 'acme/docs'] as $slug => $fullName) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $fullName]);
    }

    $this->root = Thread::factory()->create(['repo' => 'acme-api', 'title' => 'Rename widget']);
    ThreadRepository::factory()->for($this->root)->withPullRequest(4)->create(['repo' => 'acme-api', 'branch' => 'yak/root', 'pull_request_url' => 'https://github.com/acme/api/pull/4']);
    $this->web = fanOutPullRequestChild($this->root, 'acme-web', 'acme/web', 9, 'web-copy');
    $this->docs = fanOutPullRequestChild($this->root, 'acme-docs', 'acme/docs', 3, 'docs-copy');
});

function fanOutPullRequestChild(Thread $root, string $repo, string $fullName, int $number, string $name): Thread
{
    $url = "https://github.com/{$fullName}/pull/{$number}";
    $child = Thread::factory()->child($root)->create(['repo' => $repo, 'name' => $name, 'branch' => "yak/root/{$name}"]);
    ThreadRepository::factory()->for($child)->withPullRequest($number)->create(['repo' => $repo, 'role' => RepositoryRole::Primary, 'branch' => $child->branch, 'ci_status' => 'passed', 'pull_request_url' => $url]);
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => $repo, 'pr_url' => $url, 'pr_number' => $number]);

    return $child;
}

it('starts a follow-up in the sub-thread, not the parent, for a comment on its pull request', function () {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]', 'installation_id' => 0]);
    config()->set('yak.followup.github_prefixes', '/yak');
    (new ChannelServiceProvider(app()))->boot();
    Http::fake(['api.github.com/*' => Http::response([])]);
    linkGitHubPerson();
    $payload = [
        'action' => 'created',
        'issue' => ['number' => 9, 'pull_request' => ['html_url' => 'https://github.com/acme/web/pull/9']],
        'comment' => ['id' => 5, 'body' => '/yak tighten the copy', 'user' => ['login' => 'sam', 'id' => TEST_GITHUB_PERSON_ID, 'type' => 'User']],
        'repository' => ['full_name' => 'acme/web'],
    ];

    $this->postJson('/webhooks/github', $payload, ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', json_encode($payload), 'secret'), 'X-GitHub-Event' => 'issue_comment'])->assertOk();

    $pending = FollowUpPendingComment::query()->sole();
    expect(YakTask::query()->find($pending->yak_task_id)->thread_id)->toBe($this->web->id);
});

it('lists the parent and every repository sub-thread in one block and merge order, by spawn order', function () {
    $block = app(SiblingBlock::class)->render($this->root, $this->root->primaryRepository);
    $forChild = app(SiblingBlock::class)->render($this->docs, $this->docs->primaryRepository);

    expect($block)->toContain('spans 3 repositories')
        ->and(strpos($block, 'acme/api#4'))->toBeLessThan(strpos($block, 'acme/web#9'))
        ->and(strpos($block, 'acme/web#9'))->toBeLessThan(strpos($block, 'acme/docs#3'))
        ->and($forChild)->toContain('acme/web#9')
        ->and(app(MergeOrder::class)->forThread($this->root)->pluck('pull_request_number')->all())->toBe([4, 9, 3]);
});

it('keeps private repositories and titles out of the block of a public pull request', function () {
    Repository::query()->whereIn('slug', ['acme-web', 'acme-docs'])->update(['github_visibility' => GitHubVisibility::Public]);
    ThreadRepository::query()->update(['pull_request_title' => 'Secret project name']);

    $block = app(SiblingBlock::class)->render($this->web, $this->web->primaryRepository);

    expect($block)->toContain('acme/docs#3')
        ->not->toContain('acme/api')
        ->and($block)->not->toContain('Secret project name')
        ->and($block)->not->toContain('Part of');
});

it('shows the repository and pull request of repository sub-threads in the stack listing', function () {
    $rows = collect(StackListing::for($this->root))->keyBy('name');
    $text = app(StackToolRouter::class)->handle($this->root, new YakToolCall('c1', 'list_threads', []))->content;

    expect($rows[$this->root->name]['repo'])->toBeNull()
        ->and($rows['web-copy']['repo'])->toBe('acme-web')
        ->and($rows['web-copy']['pullRequestUrl'])->toBe('https://github.com/acme/web/pull/9')
        ->and($rows['web-copy']['ciStatus'])->toBe('passed')
        ->and($text)->toContain('web-copy (implement, starting) in acme-web, https://github.com/acme/web/pull/9');
});

it('keeps a sub-thread open while another pull request of the family is open, and closes the family with the last one', function () {
    $this->mock(ThreadSandbox::class)->shouldIgnoreMissing();

    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/web/pull/9', merged: true);

    expect($this->web->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($this->root->refresh()->status)->toBe(ThreadStatus::Open);

    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/docs/pull/3', merged: true);
    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/api/pull/4', merged: true);

    expect($this->web->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($this->docs->refresh()->status)->toBe(ThreadStatus::Closed)
        ->and($this->root->refresh()->status)->toBe(ThreadStatus::Closed);
});
