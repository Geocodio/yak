<?php

use App\Ai\Agents\PullRequestTitleWriter;
use App\Channels\GitHub\AppService;
use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Enums\ThreadSource;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Models\Artifact;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use App\Services\PullRequestDescription\DescriptionImages;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Services\PullRequestDescription\OwnedPullRequest;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\Threads\PullRequests\SiblingBlock;
use App\Services\WalkthroughPrSection;
use App\Support\TaskPageUrl;
use Illuminate\Support\Arr;

function publicPullRequestTask(string $repo, string $source, array $attributes = []): YakTask
{
    $author = User::query()->where('github_login', 'jcooper')->first() ?? User::factory()->withGitHub(77, 'jcooper')->create(['name' => 'Jane Cooper', 'email' => 'jane.cooper@example.com']);
    $thread = Thread::factory()->create(['repo' => $repo, 'title' => 'Secret roadmap rename']);

    return YakTask::factory()->create([
        'repo' => $repo,
        'source' => $source,
        'thread_id' => $thread->id,
        'author_user_id' => $author->id,
        'author_name' => 'Jane Cooper',
        'external_id' => $source === 'linear' ? 'LINEAR-ENG-4711' : 'ENG-4711',
        'external_url' => 'https://linear.example.com/acme/issue/ENG-4711',
        'slack_channel' => 'C0SECRET01',
        'branch_name' => 'yak/rename-widget',
        'result_summary' => "Renamed the widget.\n\nMore detail.",
        ...$attributes,
    ]);
}

it('keeps the thread, the channel, the ticket and every name out of a public pull request, and says who made it by login', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $task = publicPullRequestTask('acme/open', 'slack');

    foreach (['slack', 'linear', 'sentry', 'email', 'automation'] as $source) {
        $task->update(['source' => $source, 'external_id' => $source === 'linear' ? 'LINEAR-ENG-4711' : 'ENG-4711']);

        $body = app(PullRequestBodyBuilder::class)->build($task->fresh(), coOwnerName: 'Jane Cooper');

        expect($body)->toStartWith('<!-- yak:description -->')
            ->toContain('**@jcooper** made this with [Yak](https://github.com/Geocodio/yak). Start a comment with `/yak` to ask for a change.');

        foreach (['Opened by', 'Yak thread', 'Jane Cooper', 'jane.cooper', 'ENG-4711', 'linear.example.com', 'Slack', 'Sentry', 'C0SECRET01', 'Secret roadmap rename', 'Preview', 'started', '/threads/', 'approvals', '<picture>'] as $text) {
            expect($body)->not->toContain($text);
        }
    }

    $task->author->update(['github_login' => null]);

    expect(DescriptionSections::closing('acme/open', $task->fresh()))->toContain('Made with [Yak](')->not->toContain('@')->not->toContain('Jane');
});

it('signs with the person who started the thread in Yak, and with nobody for an automation', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $starter = User::factory()->withGitHub(78, 'priya')->create();
    $thread = Thread::factory()->create(['repo' => 'acme/open', 'created_by_user_id' => $starter->id, 'source' => ThreadSource::Dashboard]);
    $task = publicPullRequestTask('acme/open', 'dashboard', ['thread_id' => $thread->id, 'author_user_id' => null, 'started_by_user_id' => $starter->id]);

    expect(DescriptionSections::closing('acme/open', $task))->toContain('**@priya** made this with [Yak](');

    $thread->update(['source' => ThreadSource::Automation]);
    $task->update(['source' => 'automation']);

    expect(DescriptionSections::closing('acme/open', $task->fresh()))->toContain('Made with [Yak](')->not->toContain('@priya');
});

it('says which issue a public pull request closes after the summary, without a link to the dashboard', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $task = publicPullRequestTask('acme/open', 'github', ['external_id' => 'acme/open#12', 'external_url' => 'https://github.com/acme/open/issues/12']);

    expect(app(PullRequestBodyBuilder::class)->build($task))->toContain("<!-- /yak:description -->\n\n<!-- yak:header -->\nFixes #12.\n<!-- /yak:header -->")
        ->and(TaskPageUrl::forGitHub($task))->toBeNull()
        ->and(DescriptionSections::risk(PullRequestRiskReport::withoutReport('no-concerns', 0), null))->not->toContain('](');
});

it('treats a repository that Yak does not know as public', function (): void {
    $task = publicPullRequestTask('acme/unknown', 'slack');

    expect(app(PullRequestBodyBuilder::class)->build($task))->toContain('**@jcooper** made this with [Yak](')->not->toContain('Yak thread')
        ->and(TaskPageUrl::forGitHub($task))->toBeNull();
});

it('keeps the header and the dashboard link of a private pull request as they are', function (): void {
    Repository::factory()->create(['slug' => 'acme/secret']);
    $task = publicPullRequestTask('acme/secret', 'slack');

    expect(DescriptionSections::header($task))->toBe("<!-- yak:header -->\n**[Yak thread](" . TaskPageUrl::for($task) . ')** started by **@jcooper** from [a Slack message](https://linear.example.com/acme/issue/ENG-4711).' . "\n<!-- /yak:header -->")
        ->and(TaskPageUrl::forGitHub($task))->toBe(TaskPageUrl::for($task));
});

it('leaves the walkthrough player link and the dashboard out of the media of a public pull request', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $task = publicPullRequestTask('acme/open', 'slack');

    $tile = WalkthroughPrSection::posterTile($task, 'https://yak.example.com/artifacts/abc', isLinked: false);

    expect($tile)->toContain('https://yak.example.com/artifacts/abc')->not->toContain('<a href');
    expect(WalkthroughPrSection::readyFor($task, null, isPublic: true))->toBe(WalkthroughPrSection::unavailable());
});

it('links no private pull request from a public one, and still links the public one from the private one', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    $thread = Thread::factory()->create(['repo' => 'acme/secret', 'title' => 'Secret roadmap rename']);
    $private = ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/secret', 'pull_request_number' => 3, 'pull_request_title' => 'Secret title', 'merge_position' => 1]);
    $public = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/open', 'pull_request_number' => 9, 'pull_request_title' => 'Open title', 'merge_position' => 2]);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/secret-context']);

    expect(app(SiblingBlock::class)->render($thread, $public))->toBeNull();

    $fromPrivate = app(SiblingBlock::class)->render($thread, $private);

    expect($fromPrivate)->toContain('acme/open#9')->toContain('acme/secret#3');
});

it('lists only public pull requests in a public one', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    Repository::factory()->public()->create(['slug' => 'acme/open-two', 'github_full_name' => 'acme/open-two']);
    Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret']);
    $thread = Thread::factory()->create(['repo' => 'acme/open', 'title' => 'Secret roadmap rename']);
    $first = ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/open', 'pull_request_number' => 1, 'pull_request_title' => 'Open title', 'merge_position' => 1]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/secret', 'pull_request_number' => 2, 'pull_request_title' => 'Secret title', 'merge_position' => 2]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/open-two', 'pull_request_number' => 3, 'pull_request_title' => 'Other open title', 'merge_position' => 3]);
    ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/secret-context']);

    $text = app(SiblingBlock::class)->render($thread, $first);

    expect($text)->toContain('acme/open#1')->toContain('acme/open-two#3')
        ->not->toContain('acme/secret')->not->toContain('Secret')->not->toContain('Open title')->not->toContain('/threads/');
});

it('keeps the same body on a later sync', function () {
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    $task = publicPullRequestTask('acme/open', 'slack');
    $images = Mockery::mock(DescriptionImages::class);
    $images->shouldNotReceive('header');
    $images->shouldReceive('changes')->andReturn(null);
    $job = new SyncPullRequestDescriptionJob('acme/open', 1);
    $owned = new OwnedPullRequest($task, $task);
    $liveBody = app(PullRequestBodyBuilder::class)->build($task);
    $context = [
        'changeReport' => PullRequestChangeReport::fromFiles([]),
        'riskReport' => PullRequestRiskReport::withoutReport('no-concerns', 0),
        'coOwnerName' => null,
        'concernsUrl' => null,
    ];

    $found = (fn () => $this->images($images, $owned, null, $liveBody, 'abc', $context, false))->call($job);
    $sections = (fn () => $this->sections($owned, $found, $context, $liveBody))->call($job);

    expect($found['header'])->toBeNull()
        ->and($liveBody)->toContain($sections[PullRequestBodySections::HEADER])->toContain($sections[PullRequestBodySections::CLOSING])
        ->and($sections[PullRequestBodySections::CLOSING])->toContain('**@jcooper** made this with')
        ->and(implode(Arr::except($sections, PullRequestBodySections::CLOSING)))->not->toContain('](');
});

it('falls back to a neutral title in a public repo and keeps the old fallbacks in a private one', function () {
    config()->set('yak.pr_title_writer.enabled', false);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open', 'default_branch' => 'main']);
    Repository::factory()->create(['slug' => 'acme/secret', 'github_full_name' => 'acme/secret', 'default_branch' => 'main']);
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('compareFilesOrFail')->andReturn([]);
    $titleOf = fn (YakTask $task): string => (fn () => $this->buildPrTitle($github, Repository::where('slug', $task->repo)->first(), 1))->call(new CreatePullRequestJob($task));

    $public = publicPullRequestTask('acme/open', 'slack', ['description' => 'Fix ENG-4711 for Jane']);
    $private = publicPullRequestTask('acme/secret', 'slack', ['description' => 'Fix ENG-4711 for Jane']);

    expect($titleOf($public))->toBe('Changes by Yak')
        ->and($titleOf($private))->toBe('Fix ENG-4711 for Jane');

    $threadTitle = fn (ThreadRepository $row): string => (fn () => $this->title($row->thread, null, $row->repo, []))->call(new OpenRepositoryPullRequestJob($row->id));

    expect($threadTitle(ThreadRepository::factory()->for(Thread::factory()->create(['title' => 'Secret roadmap rename']))->create(['repo' => 'acme/open'])))->toBe('Changes by Yak')
        ->and($threadTitle(ThreadRepository::factory()->for(Thread::factory()->create(['title' => 'Secret roadmap rename']))->create(['repo' => 'acme/secret'])))->toBe('Secret roadmap rename');
});

it('titles a pull request in a repository other than the task\'s from its own commits alone', function () {
    config()->set('yak.pr_title_writer.enabled', true);
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open', 'default_branch' => 'main']);
    $thread = Thread::factory()->create(['title' => 'Secret roadmap rename']);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/secret', 'description' => 'Fix ENG-4711 for Jane', 'result_summary' => 'Renamed it for Jane.']);
    $row = ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/open']);
    PullRequestTitleWriter::fake(['Rename the open widget'])->preventStrayPrompts();
    $titleOf = fn (array $subjects): string => (fn () => $this->title($thread, $task, 'acme/open', $subjects))->call(new OpenRepositoryPullRequestJob($row->id));

    expect($titleOf([]))->toBe('Changes by Yak')
        ->and($titleOf(['Rename the widget']))->toBe('Rename the open widget');
    PullRequestTitleWriter::assertPrompted(fn ($prompt): bool => str_contains((string) $prompt->prompt, '- Rename the widget')
        && ! str_contains((string) $prompt->prompt, 'ENG-4711') && ! str_contains((string) $prompt->prompt, 'Jane'));
});

it('puts a walkthrough into a public pull request without the address of its player', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/open']);
    $task = publicPullRequestTask('acme/open', 'slack');
    Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'video', 'role' => 'cut', 'filename' => 'cut.mp4', 'disk_path' => 'cut.mp4']);
    $blocks = app(PullRequestBodyBuilder::class)->mediaBlocks($task, 'https://yak.example.com/artifacts/poster');

    expect(implode($blocks))->toContain('https://yak.example.com/artifacts/poster')
        ->not->toContain(WalkthroughPrSection::playerUrl($task));

    // Without an image the text would be the plain link to the player.
    expect(implode(app(PullRequestBodyBuilder::class)->mediaBlocks($task)))->not->toContain(WalkthroughPrSection::playerUrl($task));
});

it('writes a finished walkthrough into an older public body without the address of its player', function (): void {
    Repository::factory()->public()->create(['slug' => 'acme/open', 'github_full_name' => 'acme/open']);
    $task = publicPullRequestTask('acme/open', 'slack', ['pr_url' => 'https://github.com/acme/open/pull/5', 'pr_number' => 5]);
    $written = '';
    $github = Mockery::mock(AppService::class);
    $github->shouldReceive('getPullRequest')->andReturn(['body' => "Intro\n\n<!-- yak:walkthrough -->\nRendering\n<!-- /yak:walkthrough -->"]);
    $github->shouldReceive('updatePullRequest')->once()->andReturnUsing(function (int $installation, string $repo, int $number, array $data) use (&$written): array {
        $written = $data['body'];

        return [];
    });
    app()->instance(AppService::class, $github);

    app(PullRequestBodyUpdater::class)->setWalkthroughMedia('acme/open', 5, $task, 'https://yak.example.com/artifacts/poster', 12.0);

    expect($written)->toContain('Intro')->not->toContain('Rendering')->not->toContain(WalkthroughPrSection::playerUrl($task));
});
