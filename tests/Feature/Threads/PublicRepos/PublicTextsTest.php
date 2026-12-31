<?php

use App\Ai\Agents\PullRequestTitleWriter;
use App\Channels\GitHub\AppService;
use App\Channels\GitHub\NotificationDriver as PublicTextsGitHubDriver;
use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\DataTransferObjects\TaskStop;
use App\Enums\CoOwnerRequestStatus;
use App\Enums\DeploymentStatus;
use App\Enums\NotificationType;
use App\Enums\StopKind;
use App\Enums\ThreadKind;
use App\Jobs\PostScopeWideningCommentJob;
use App\Jobs\SendNotificationJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\BranchDeployment;
use App\Models\CoOwnerRequest;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use App\Services\DeploymentGitHubSync;
use App\Services\PullRequestDescription\OwnedPullRequest;
use App\Services\PullRequestDescription\RiskReporter;
use App\Services\PullRequestTitle;
use App\Services\Stacks\ChildSpawner;
use App\Services\Tasks\StopMessage;
use App\Services\Tasks\TaskActions;
use App\Services\Teleport\Teleports;
use App\Services\Threads\GuardStopNotifier;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

function publicTextsRepository(string $visibility, array $attributes = []): Repository
{
    $factory = Repository::factory();

    return ($visibility === 'private' ? $factory : $factory->{$visibility}())->create($attributes);
}

function publicTextsTask(string $visibility, array $attributes = []): YakTask
{
    $repository = publicTextsRepository($visibility);

    return YakTask::factory()->create(['source' => 'github', 'repo' => $repository->slug, 'description' => 'Fix ENG-4711 for Jane Cooper', 'result_summary' => 'Renamed the widget.', ...$attributes]);
}

it('keeps the private request out of the title prompt of a public repo, and sends it from a private one', function (string $visibility, bool $holdsRequest): void {
    config()->set('yak.pr_title_writer.enabled', true);
    PullRequestTitleWriter::fake(['Rename the widget']);

    (new PullRequestTitle)->generate(publicTextsTask($visibility));

    PullRequestTitleWriter::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->prompt, 'Fix ENG-4711') === $holdsRequest && str_contains((string) $prompt->prompt, 'Renamed the widget.'));

    if (! $holdsRequest) {
        expect((new PullRequestTitle)->generate(publicTextsTask($visibility, ['result_summary' => null])))->toBeNull();
    }
})->with([['public', false], ['unknownVisibility', false], ['private', true]]);

it('marks a public deployment inactive with no address or text before it deletes it', function () {
    config()->set('yak.channels.github.installation_id', 42);
    $repository = Repository::factory()->public()->create();
    $deployment = BranchDeployment::factory()->destroyed()->create(['repository_id' => $repository->id, 'github_deployment_id' => 987, 'failure_reason' => 'Secret failure text']);
    $github = Mockery::mock(AppService::class);
    $this->app->instance(AppService::class, $github);
    $github->shouldReceive('createDeploymentStatus')->once()->ordered()->with(42, $repository->github_full_name, 987, 'inactive', null, null, '');
    $github->shouldReceive('deleteDeployment')->once()->ordered()->with(42, $repository->github_full_name, 987);

    // Nothing but the removal goes to GitHub.
    app(DeploymentGitHubSync::class)->sync($deployment, DeploymentStatus::Running);
    app(DeploymentGitHubSync::class)->sync($deployment, DeploymentStatus::Destroyed);

    expect($deployment->fresh()->github_deployment_id)->toBeNull();
});

it('keeps the id of a public deployment that GitHub refuses to delete, and logs what is left', function () {
    config()->set('yak.channels.github.installation_id', 42);
    Log::spy();
    $repository = Repository::factory()->public()->create();
    $deployment = BranchDeployment::factory()->destroyed()->create(['repository_id' => $repository->id, 'github_deployment_id' => 987]);
    $github = Mockery::mock(AppService::class);
    $this->app->instance(AppService::class, $github);
    $github->shouldReceive('createDeploymentStatus')->once();
    $github->shouldReceive('deleteDeployment')->once()->andThrow(new RuntimeException('refused'));
    Log::shouldReceive('channel')->with('yak')->andReturnSelf();

    expect(fn () => app(DeploymentGitHubSync::class)->sync($deployment, DeploymentStatus::Destroyed))->toThrow(RuntimeException::class);
    expect($deployment->fresh()->github_deployment_id)->toBe(987);
});

function publicTextsFakeComments(): void
{
    config()->set('yak.channels.github.installation_id', 12345);
    Http::fake(['api.github.com/repos/*/comments' => Http::response(['id' => 1])]);
    GitHubInstallationToken::factory()->create(['installation_id' => 12345, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
}

/** @return list<string> the bodies of the comments, in order */
function publicTextsComments(): array
{
    return Http::recorded(fn ($request): bool => str_contains($request->url(), 'comments'))->map(fn ($pair): string => $pair[0]['body'])->values()->all();
}

it('writes the dashboard link and the pages of this Yak to GitHub only for a private repo', function (): void {
    publicTextsFakeComments();
    $page = url('/threads/abc123');
    $token = url('/artifacts/public/01ABC');
    $text = "A turn stopped. See [the thread]({$page}) or {$page} now.\n\n![shot]({$token})\n\nMore at [other]({$page}).";

    foreach (['public', 'unknownVisibility', 'private'] as $number => $visibility) {
        app(PublicTextsGitHubDriver::class)->send(publicTextsTask($visibility, ['pr_url' => "https://github.com/acme/x/pull/{$number}"]), NotificationType::Error, $text);
    }

    [$public, $unknown, $private] = publicTextsComments();

    expect($public)->toBe("A turn stopped. See the thread or Yak now.\n\n![shot]({$token})\n\nMore at other.")
        ->and($unknown)->toBe($public)
        ->and($private)->toContain("[the thread]({$page})")->toContain('[View on Dashboard](');
});

it('words a stop and a question for GitHub without a link in a public repo, and keeps the other channels linked', function () {
    $stop = new TaskStop(StopKind::YakStopped, 'Summary.', 'raw exception text /var/www host.internal');
    $public = publicTextsTask('public');
    $private = publicTextsTask('private');
    $slack = publicTextsTask('public', ['source' => 'slack']);

    expect(StopMessage::forSourceChannel($public, $stop))->toBe("Summary.\n\nPress Retry on the thread, or write a note there, and Yak will try again. Yak reference: `{$public->public_id}`")
        ->and(StopMessage::forSourceChannel($private, $stop))->toContain(TaskPageUrl::for($private))
        ->and(StopMessage::forSourceChannel($slack, $stop))->toContain(TaskPageUrl::for($slack))
        ->and(StopMessage::forSourceChannel($public, $stop))->not->toContain('raw exception');

    expect(ClarificationMessage::pointToForm($public))->toBe('Please answer in Yak.')
        ->and(ClarificationMessage::pointToForm($private))->toContain('Please answer on the thread: ')
        ->and(ClarificationMessage::pointToForm($slack))->toContain('Please answer on the thread: ')
        ->and(ClarificationMessage::pointToForm($slack, onGitHub: true))->toBe('Please answer in Yak.');
});

function publicTextsWideningBody(string $visibility, ?string $login, string $name): string
{
    $repository = publicTextsRepository($visibility);
    $task = YakTask::factory()->create(['repo' => $repository->slug]);
    $decider = User::factory()->create(['name' => $name, 'github_login' => $login]);
    $request = new CoOwnerRequest(['decided_by_login' => $login]);
    $request->setRelation('decidedBy', $decider);

    return (fn () => $this->body($request, 'Authentication', $repository->isPublicOnGitHub()))->call(new PostScopeWideningCommentJob($task, 1));
}

it('names the co-owner by GitHub login only in a public repo', function () {
    expect(publicTextsWideningBody('public', 'sam', 'Sam Jones'))->toBe('The latest push touches **Authentication**, which was not part of what @sam approved. @sam, can you take a look before this merges?')
        ->and(publicTextsWideningBody('public', null, 'Sam Jones'))->toBe('The latest push touches **Authentication**, which was not part of what the co-owner approved. Can the co-owner take a look before this merges?')
        ->and(publicTextsWideningBody('private', 'sam', 'Sam Jones'))->toBe('The latest push touches **Authentication**, which was not part of what **Sam** @sam approved. Sam, can you take a look before this merges?');
});

it('names a sub-thread branch without the parent branch or name in a public repo, and never stores the old name', function (): void {
    $seen = [];
    Thread::created(function (Thread $created) use (&$seen): void {
        $seen[$created->id] = $created->branch;
    });

    foreach (['public' => true, 'unknownVisibility' => true, 'private' => false] as $visibility => $isNeutral) {
        $repository = publicTextsRepository($visibility);
        $parent = Thread::factory()->create(['repo' => $repository->slug, 'branch' => 'secret-parent', 'sandbox_container' => 'c', 'sandbox_state' => 'running']);
        ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => $repository->slug]);

        $child = app(ChildSpawner::class)->spawn($parent, 'secret-helper', 'Do it.', ThreadKind::Implement, null);

        expect($child->branch)->toBe($isNeutral ? 'yak/thread-' . $child->id : 'yak/secret-parent/secret-helper')
            ->and($child->repositories()->value('branch'))->toBe($child->branch);

        if ($isNeutral) {
            expect($seen[$child->id])->toBeNull();
        }
    }
});

it('replaces the private header and signs at the end in a public pull request that still has a private one', function () {
    $task = publicTextsTask('public', ['author_user_id' => User::factory()->withGitHub(88, 'jcooper')->create()->id]);
    $job = new SyncPullRequestDescriptionJob($task->repo, 1);
    $owned = new OwnedPullRequest($task, $task);
    $context = ['changeReport' => PullRequestChangeReport::fromFiles([]), 'riskReport' => PullRequestRiskReport::withoutReport('no-concerns', 0), 'coOwnerName' => null, 'concernsUrl' => null];
    $old = "Intro by a person\n\n<!-- yak:header -->\n**[Yak thread](https://yak.example/threads/x)** started by **Jane Cooper**.\n<!-- /yak:header -->";

    $sections = (fn () => $this->sections($owned, ['header' => null, 'changes' => null, 'poster' => null], $context, $old))->call($job);

    expect($sections['header'])->toBe("<!-- yak:header -->\n\n<!-- /yak:header -->")
        ->and($sections['closing'])->toContain('**@jcooper** made this with [Yak](');
});

it('removes the old sibling block from a public pull request that has nothing to list', function () {
    config()->set('yak.channels.github.installation_id', 1);
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    $thread = Thread::factory()->create(['repo' => 'acme/open']);
    ThreadRepository::factory()->for($thread)->withPullRequest(5)->create(['repo' => 'acme/open', 'merge_position' => 1]);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(6)->create(['repo' => 'acme/secret', 'merge_position' => 2]);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/open/pulls/5' => Http::response(['body' => "Intro\n\n<!-- yak:siblings -->\nacme/secret#6 Secret title\n<!-- /yak:siblings -->"]),
        'api.github.com/repos/acme/secret/pulls/6' => Http::response(['body' => '']),
    ]);

    RefreshSiblingBlocksJob::dispatchSync($thread->id);

    $patch = Http::recorded(fn ($request): bool => $request->method() === 'PATCH' && str_contains($request->url(), 'acme/open'))->first()[0]->data()['body'];
    expect($patch)->not->toContain('Secret title')->toContain('<!-- yak:siblings -->')->toContain('Intro');
});

it('counts a name as public when any repository with that slug or GitHub name is', function () {
    Repository::factory()->create(['slug' => 'acme/same', 'github_full_name' => 'acme/other']);
    Repository::factory()->public()->create(['slug' => 'acme/other', 'github_full_name' => 'acme/same']);
    Repository::factory()->create(['slug' => 'acme/closed', 'github_full_name' => 'acme/closed']);

    expect(Repository::isPublicByName('acme/same'))->toBeTrue()
        ->and(Repository::isPublicByName('acme/closed'))->toBeFalse()
        ->and(Repository::isPublicByName('acme/gone'))->toBeTrue()
        ->and(Repository::publicAmongSlugs(['acme/same', 'acme/other', 'acme/gone']))->toBe(['acme/other', 'acme/gone']);
});

it('sends the runaway stop notice to a public pull request without the thread link', function () {
    Queue::fake();
    $task = publicTextsTask('public');
    $thread = Thread::factory()->create(['repo' => $task->repo]);
    $task->forceFill(['thread_id' => $thread->id])->save();
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);

    app(GuardStopNotifier::class)->ask($run, 'turns', 90);

    Queue::assertPushed(SendNotificationJob::class, fn ($job): bool => ! str_contains($job->message, '/threads/'));
});

it('names no private repository in the reroute notice on GitHub', function () {
    $task = publicTextsTask('public');
    $actions = app(TaskActions::class);
    $named = fn (string $repository): string => (fn () => $this->namedForNotice($task, $repository))->call($actions);
    Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);

    expect($named('acme/secret'))->toBe('another repository')->and($named('acme/open'))->toBe('acme/open');

    $task->forceFill(['source' => 'slack'])->save();

    expect($named('acme/secret'))->toBe('acme/secret');
});

it('writes no co-owner name and no page of this Yak when it syncs a public pull request', function (): void {
    config()->set('yak.channels.github.installation_id', 77);
    $task = publicTextsTask('public', ['pr_number' => 9]);
    $approver = User::factory()->create(['name' => 'Grace Hopper']);
    CoOwnerRequest::factory()->create(['task_id' => $task->id, 'root_task_id' => $task->id, 'status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => $approver->id]);
    $body = "<!-- yak:header -->\n\n<!-- /yak:header -->\n\n<!-- yak:risk -->\n\n<!-- /yak:risk -->";
    $this->mock(RiskReporter::class)->shouldReceive('report')->andReturn(PullRequestRiskReport::judged('touched', 'high', 9, 3, [['name' => 'Billing', 'approval' => 'always_human', 'evidence' => 'Changes charges.']]));
    $github = $this->mock(AppService::class)->shouldIgnoreMissing();
    $github->shouldReceive('getPullRequest')->andReturnUsing(function () use (&$body): array {
        return ['state' => 'open', 'head' => ['sha' => 'sha-1'], 'user' => ['login' => 'yak-bot[bot]', 'type' => 'Bot'], 'body' => $body];
    });
    $github->shouldReceive('confirmedAppBotLogin', 'appBotLogin')->andReturn('yak-bot[bot]');
    $github->shouldReceive('listPullRequestFilesOrFail')->andReturn([['filename' => 'app/Foo.php', 'additions' => 4, 'deletions' => 1]]);
    $github->shouldReceive('updatePullRequest')->andReturnUsing(function (int $installation, string $repo, int $number, array $data) use (&$body): array {
        $body = $data['body'];

        return [];
    });

    app()->call([new SyncPullRequestDescriptionJob($task->repo, 9), 'handle']);

    expect($body)->toContain('Billing')->not->toContain('Grace')->not->toContain('](' . url('/'));
});

it('leaves the name of the person who cancels out of the notice on GitHub', function (string $visibility, string $notice): void {
    Queue::fake();
    $task = publicTextsTask($visibility);

    app(TaskActions::class)->cancel($task, User::factory()->create(['name' => 'Jane Cooper']));

    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->message === $notice);
})->with([
    'public' => ['public', 'Task cancelled from the dashboard.'],
    'private' => ['private', 'Task cancelled from the dashboard by Jane Cooper.'],
]);

it('signs a public pull request without a task with Yak alone', function () {
    $task = publicTextsTask('public');
    $job = new SyncPullRequestDescriptionJob($task->repo, 1);
    $owned = new OwnedPullRequest(null, null);
    $context = ['changeReport' => PullRequestChangeReport::fromFiles([]), 'riskReport' => PullRequestRiskReport::withoutReport('no-concerns', 0), 'coOwnerName' => null, 'concernsUrl' => null];

    $sections = (fn () => $this->sections($owned, ['header' => null, 'changes' => null, 'poster' => null], $context, ''))->call($job);

    expect($sections['header'])->toBe("<!-- yak:header -->\n\n<!-- /yak:header -->")
        ->and($sections['closing'])->toContain('Made with [Yak](');
});

it('picks a neutral branch for a new teleported thread in a public repo and the title branch in a private one', function () {
    $public = publicTextsRepository('public', ['slug' => 'acme/tp-open', 'default_branch' => 'main']);
    $private = publicTextsRepository('private', ['slug' => 'acme/tp-closed', 'default_branch' => 'main']);
    $thread = Thread::factory()->create(['repo' => $public->slug, 'branch' => null, 'name' => 'Secret Plan']);
    $plan = (fn () => $this->repoPlan($thread, [
        ['repo' => $public->slug, 'role' => 'primary', 'branch' => 'main'],
        ['repo' => $private->slug, 'role' => 'changes', 'branch' => 'main'],
    ], [$public, $private], true))->call(app(Teleports::class));

    expect($plan[0]['branch'])->toBe('yak/thread-' . $thread->id)->and($plan[1]['branch'])->toBe('yak/secret-plan');
});

it('rewrites only the addresses of this Yak in a text for a public repo', function (): void {
    config()->set('yak.deployments.hostname_suffix', '.previews.test');
    $driver = app(PublicTextsGitHubDriver::class);
    $rewrite = fn (string $text): string => (fn () => $this->withoutPageLinks($text))->call($driver);
    $cases = [
        'no address, nothing changes' => ["```\n  code   x\n```\n| a    | b |\n|------|---|\nline  \nbreak  \n", "```\n  code   x\n```\n| a    | b |\n|------|---|\nline  \nbreak  \n"],
        'markdown link keeps its words' => ['see [the thread](http://localhost/threads/9) now', 'see the thread now'],
        'html link keeps its words' => ['see <a href="http://localhost/threads/9">the thread</a> now', 'see the thread now'],
        'bare address becomes Yak' => ['see http://localhost/threads/9', 'see Yak'],
        'angle brackets go with the address' => ['see <http://localhost/threads/9> now', 'see Yak now'],
        'image of a page goes away' => ['a ![shot](http://localhost/threads/9/shot.png) b', 'a  b'],
        'address in code is replaced' => ['run `curl http://localhost/x`', 'run `curl Yak`'],
        'any case, port and https' => ['HTTPS://LOCALHOST:8000/x?y#z', 'Yak'],
        'subdomain and preview host' => ['http://pr.localhost/y and https://feature-x.previews.test/', 'Yak and Yak'],
        'address without a path' => ['at http://localhost', 'at Yak'],
        'other hosts stay' => ['http://localhost.other.net/x http://localhostx.com/y http://example.com/localhost', 'http://localhost.other.net/x http://localhostx.com/y http://example.com/localhost'],
        'token link stays' => ['![s](http://localhost/artifacts/public/01A)', '![s](http://localhost/artifacts/public/01A)'],
        'token link with dots in the path goes' => ['http://localhost/artifacts/public/../threads/1 http://localhost/artifacts/public/%2e%2e/threads/1 http://localhost/artifacts/public/%252e%252e/x', 'Yak Yak Yak'],
    ];

    foreach ($cases as $case => [$text, $expected]) {
        expect($rewrite($text))->toBe($expected, $case);
    }
});
