<?php

use App\Channels\GitHub\AllowedPeople;
use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryMode;
use App\Jobs\HandleCiJobFailureJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\CiJobFailure;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Providers\ChannelServiceProvider;
use App\Services\Automations\Events\GitHubEventSource;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('yak.channels.github', ['app_id' => '123', 'private_key' => 'key', 'webhook_secret' => 'secret', 'app_bot_login' => 'yak-bot[bot]']);
    (new ChannelServiceProvider(app()))->boot();
    Queue::fake()->except([ProcessWebhookJob::class]);
    $this->repository = Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'deployments_enabled' => false]);
});

/** @param  list<string>  $kinds */
function eventsAreaGitHubListener(array $kinds, array $filters = []): Automation
{
    return Automation::factory()->active()->event()->create(['event_trigger' => ['kinds' => $kinds, 'batch' => 'each', 'filters' => $filters], 'repository_mode' => RepositoryMode::All]);
}

function eventsAreaGitHubPost(string $event, array $payload): void
{
    $payload['repository'] = ['full_name' => 'acme/web'];

    test()->postJson('/webhooks/ci/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-GitHub-Delivery' => 'delivery-' . md5((string) json_encode($payload)),
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ])->assertOk();
}

/** @return array<string, mixed> */
function eventsAreaPullRequest(array $over = []): array
{
    return ['number' => 9, 'title' => 'Fix totals', 'html_url' => 'https://github.com/acme/web/pull/9', 'merged' => false, 'author_association' => 'MEMBER', 'user' => ['login' => 'ada'], 'base' => ['ref' => 'main'], 'head' => ['ref' => 'fix', 'sha' => 'abc'], 'labels' => [['name' => 'bug']], ...$over];
}

/** @return list<string> */
function eventsAreaKinds(Automation $automation): array
{
    return $automation->events()->orderBy('id')->get()->map(fn ($event): string => $event->kind->value)->all();
}

it('records an opened, merged and closed pull request once each with its facts', function (): void {
    $automation = eventsAreaGitHubListener(['pull_request.merged', 'pull_request.closed_unmerged', 'pull_request.opened'], ['authors' => ['ada']]);
    $merged = ['action' => 'closed', 'pull_request' => eventsAreaPullRequest(['merged' => true, 'merged_at' => '2027-01-01T00:00:00Z'])];

    eventsAreaGitHubPost('pull_request', ['action' => 'opened', 'pull_request' => eventsAreaPullRequest()]);
    eventsAreaGitHubPost('pull_request', $merged);
    eventsAreaGitHubPost('pull_request', $merged);
    eventsAreaGitHubPost('pull_request', ['action' => 'closed', 'pull_request' => eventsAreaPullRequest(['number' => 10, 'html_url' => 'https://github.com/acme/web/pull/10'])]);
    eventsAreaGitHubPost('pull_request', ['action' => 'synchronize', 'pull_request' => eventsAreaPullRequest()]);

    $event = $automation->events()->orderBy('id')->get()[1];
    expect(eventsAreaKinds($automation))->toBe(['pull_request.opened', 'pull_request.merged', 'pull_request.closed_unmerged'])
        ->and($event->repository)->toBe('acme/web')
        ->and($event->payload)->toBe(['number' => 9, 'title' => 'Fix totals', 'url' => 'https://github.com/acme/web/pull/9', 'author' => 'ada', 'base' => 'main', 'head' => 'fix', 'labels' => ['bug'], 'merged' => true, 'merged_at' => '2027-01-01T00:00:00Z']);
});

it('does not wake the automation whose own pull request was merged', function (): void {
    $automation = eventsAreaGitHubListener(['pull_request.merged']);
    $other = eventsAreaGitHubListener(['pull_request.merged']);
    $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'trigger_depth' => 1]);
    $thread = Thread::factory()->create(['started_by_run_id' => $run->id]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/web', 'pull_request_url' => 'https://github.com/acme/web/pull/9']);

    eventsAreaGitHubPost('pull_request', ['action' => 'closed', 'pull_request' => eventsAreaPullRequest(['merged' => true])]);

    expect($automation->events()->count())->toBe(0)
        ->and($other->events()->sole())->origin_automation_id->toBe($automation->id)->trigger_depth->toBe(1)->origin_chain->toBe([$automation->id]);
});

it('records a submitted review, and a request for changes as its own event too', function (): void {
    $automation = eventsAreaGitHubListener(['pull_request.review_submitted', 'pull_request.changes_requested']);
    $review = fn (string $state, int $id, string $action = 'submitted'): array => ['action' => $action, 'review' => ['id' => $id, 'author_association' => 'MEMBER', 'state' => $state, 'user' => ['login' => 'grace'], 'body' => 'Please check'], 'pull_request' => eventsAreaPullRequest()];

    eventsAreaGitHubPost('pull_request_review', $review('APPROVED', 1));
    eventsAreaGitHubPost('pull_request_review', $review('changes_requested', 2));
    eventsAreaGitHubPost('pull_request_review', $review('changes_requested', 3, 'edited'));

    expect(eventsAreaKinds($automation))->toBe(['pull_request.review_submitted', 'pull_request.review_submitted', 'pull_request.changes_requested'])
        ->and($automation->events()->orderBy('id')->first()->payload['state'])->toBe('approved')
        ->and($automation->events()->where('kind', 'pull_request.changes_requested')->sole()->payload)->toMatchArray(['reviewer' => 'grace', 'state' => 'changes_requested', 'body' => 'Please check', 'number' => 9]);
});

it('records a push to the default branch with its changed paths', function (): void {
    $automation = eventsAreaGitHubListener(['push.default_branch'], ['paths' => ['docs/*']]);
    $push = fn (string $ref, array $commits, string $after, bool $deleted = false): array => ['ref' => $ref, 'after' => $after, 'before' => 'b0', 'deleted' => $deleted, 'pusher' => ['name' => 'ada'], 'head_commit' => ['message' => 'Docs'], 'commits' => $commits];

    eventsAreaGitHubPost('push', $push('refs/heads/main', [['added' => ['docs/a.md'], 'modified' => ['app/b.php'], 'removed' => []], ['added' => [], 'modified' => ['docs/a.md'], 'removed' => ['docs/c.md']]], 'sha1'));
    eventsAreaGitHubPost('push', $push('refs/heads/main', [['added' => ['app/a.php']]], 'sha2'));
    eventsAreaGitHubPost('push', $push('refs/heads/feature', [['added' => ['docs/b.md']]], 'sha3'));
    eventsAreaGitHubPost('push', $push('refs/heads/main', [['added' => ['docs/d.md']]], 'sha4', deleted: true));

    expect($automation->events()->sole()->payload)->toBe(['branch' => 'main', 'sha' => 'sha1', 'before' => 'b0', 'author' => 'ada', 'message' => 'Docs', 'commit_count' => 2, 'paths' => ['docs/a.md', 'app/b.php', 'docs/c.md']]);
});

it('records issues that are opened or labeled and releases that are published', function (): void {
    $issues = eventsAreaGitHubListener(['issue.opened', 'issue.labeled'], ['labels' => ['bug']]);
    $releases = eventsAreaGitHubListener(['release.published'], ['authors' => ['ada']]);
    $issue = ['number' => 3, 'id' => 33, 'title' => 'Broken', 'html_url' => 'https://github.com/acme/web/issues/3', 'author_association' => 'COLLABORATOR', 'user' => ['login' => 'ada'], 'labels' => [['name' => 'bug']], 'body' => 'It broke'];
    $release = ['id' => 5, 'tag_name' => 'v1.2', 'name' => 'One two', 'html_url' => 'https://github.com/acme/web/releases/v1.2', 'author' => ['login' => 'ada'], 'prerelease' => false, 'body' => 'Notes'];

    eventsAreaGitHubPost('issues', ['action' => 'opened', 'issue' => $issue]);
    eventsAreaGitHubPost('issues', ['action' => 'labeled', 'issue' => $issue, 'label' => ['name' => 'bug']]);
    eventsAreaGitHubPost('issues', ['action' => 'closed', 'issue' => $issue]);
    eventsAreaGitHubPost('release', ['action' => 'published', 'release' => $release]);
    eventsAreaGitHubPost('release', ['action' => 'created', 'release' => [...$release, 'id' => 6]]);

    expect(eventsAreaKinds($issues))->toBe(['issue.opened', 'issue.labeled'])
        ->and($issues->events()->orderBy('id')->get()[1]->payload)->toBe(['number' => 3, 'title' => 'Broken', 'url' => 'https://github.com/acme/web/issues/3', 'author' => 'ada', 'labels' => ['bug'], 'label' => 'bug', 'body' => 'It broke'])
        ->and($releases->events()->sole()->payload)->toBe(['tag' => 'v1.2', 'title' => 'One two', 'url' => 'https://github.com/acme/web/releases/v1.2', 'author' => 'ada', 'is_prerelease' => false, 'body' => 'Notes']);
});

it('leaves a new issue that asks Yak itself to Yak', function (bool $isPermitted, int $events): void {
    $automation = eventsAreaGitHubListener(['issue.opened']);
    $people = Mockery::mock(AllowedPeople::class)->shouldIgnoreMissing();
    $people->shouldReceive('permits')->andReturn($isPermitted);
    $people->shouldReceive('knownToPermit')->andReturn($isPermitted);
    app()->instance(AllowedPeople::class, $people);

    config()->set('yak.followup.github_prefixes', '/yak');

    eventsAreaGitHubPost('issues', ['action' => 'opened', 'issue' => ['number' => 3, 'id' => 33, 'user' => ['login' => 'ada'], 'body' => '/yak please fix this']]);

    expect($automation->events()->count())->toBe($events);
})->with(['by a permitted person' => [true, 0], 'by somebody else' => [false, 1]]);

it('takes issues, pull requests and reviews of a public repository only from its owner, members and collaborators', function (): void {
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $automation = eventsAreaGitHubListener(['issue.opened', 'pull_request.opened', 'pull_request.review_submitted']);
    $issue = fn (int $id, string $association): array => ['action' => 'opened', 'issue' => ['number' => $id, 'id' => $id, 'author_association' => $association, 'user' => ['login' => 'x']]];
    $review = fn (int $id, string $reviewer, string $author): array => ['action' => 'submitted', 'review' => ['id' => $id, 'state' => 'approved', 'author_association' => $reviewer], 'pull_request' => eventsAreaPullRequest(['number' => $id, 'author_association' => $author])];

    foreach ([1 => 'NONE', 2 => 'FIRST_TIME_CONTRIBUTOR', 3 => 'OWNER', 4 => 'MEMBER', 5 => 'COLLABORATOR'] as $id => $association) {
        eventsAreaGitHubPost('issues', $issue($id, $association));
    }
    eventsAreaGitHubPost('pull_request', ['action' => 'opened', 'pull_request' => eventsAreaPullRequest(['author_association' => 'CONTRIBUTOR'])]);
    eventsAreaGitHubPost('pull_request_review', $review(6, 'NONE', 'MEMBER'));
    eventsAreaGitHubPost('pull_request_review', $review(7, 'MEMBER', 'NONE'));

    expect($automation->events()->orderBy('id')->get()->map(fn ($event): int => $event->payload['number'])->all())->toBe([3, 4, 5]);
});

it('does not ask for an association in a private repository', function (): void {
    $automation = eventsAreaGitHubListener(['issue.opened']);

    eventsAreaGitHubPost('issues', ['action' => 'opened', 'issue' => ['number' => 1, 'id' => 1, 'user' => ['login' => 'x']]]);

    expect($automation->events()->count())->toBe(1);
});

it('records a failed job on the default branch once, and a job that recovered', function (): void {
    $automation = eventsAreaGitHubListener(['ci.failed_default_branch', 'ci.recovered_default_branch'], ['jobs' => ['tests']]);
    $failure = CiJobFailure::factory()->create(['repo' => 'acme/web', 'branch' => 'main', 'job_name' => 'tests', 'job_id' => 77]);
    $feature = CiJobFailure::factory()->create(['repo' => 'acme/web', 'branch' => 'feature', 'job_name' => 'tests', 'job_id' => 78]);
    $source = app(GitHubEventSource::class);

    $source->ciFailed($this->repository, $failure);
    $source->ciFailed($this->repository, $failure);
    $source->ciFailed($this->repository, $feature);
    $source->ciRecovered($this->repository, 'CI', 'tests', 'abc', 'https://example.test/job', '99');

    expect(eventsAreaKinds($automation))->toBe(['ci.failed_default_branch', 'ci.recovered_default_branch'])
        ->and($automation->events()->orderBy('id')->first()->payload)->toBe(['workflow' => $failure->workflow_name, 'job' => 'tests', 'failed_step' => $failure->failed_step, 'branch' => 'main', 'sha' => $failure->head_sha, 'url' => $failure->job_url, 'author' => $failure->actor_login])
        ->and($automation->events()->orderByDesc('id')->first()->payload)->toBe(['workflow' => 'CI', 'job' => 'tests', 'branch' => 'main', 'sha' => 'abc', 'url' => 'https://example.test/job']);
});

it('records the failure from the job that saves it', function (): void {
    $automation = eventsAreaGitHubListener(['ci.failed_default_branch']);
    $github = Mockery::mock(AppService::class)->shouldIgnoreMissing();
    $github->shouldReceive('getWorkflowRun')->andReturn(['path' => '.github/workflows/ci.yml', 'name' => 'CI', 'event' => 'push', 'head_repository_full_name' => 'acme/web', 'head_sha' => 'x', 'head_branch' => 'main']);
    $github->shouldReceive('isTag')->andReturnFalse();
    config()->set('yak.channels.github.installation_id', 99);

    try {
        (new HandleCiJobFailureJob($this->repository->id, ['workflow_job' => ['id' => 501, 'run_id' => 1, 'name' => 'tests', 'workflow_name' => 'CI', 'head_branch' => 'main', 'head_sha' => 'abc', 'conclusion' => 'failure', 'steps' => [['name' => 'phpunit', 'conclusion' => 'failure']]], 'sender' => ['login' => 'ada']]))->handle($github);
    } catch (Throwable) {
        // What happens after the failure is saved is not the matter here.
    }

    expect($automation->events()->sole()->payload)->toMatchArray(['job' => 'tests', 'failed_step' => 'phpunit', 'branch' => 'main']);
});
