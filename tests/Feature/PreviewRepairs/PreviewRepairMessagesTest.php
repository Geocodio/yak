<?php

use App\Channels\GitHub\AppService;
use App\Channels\Slack\PreviewRepairMessenger;
use App\Enums\PreviewRepairVerdict;
use App\Jobs\SendPreviewRepairMessagesJob;
use App\Models\BranchDeployment;
use App\Models\PreviewRepair;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PreviewRepair\PreviewRepairRecipients;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'yak.channels.slack.bot_token' => 'xoxb-test',
        'yak.channels.slack.feed_channel' => 'CFEED',
        'yak.channels.github.installation_id' => 1,
    ]);
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $this->github = Mockery::mock(AppService::class);
    $this->github->shouldReceive('getPullRequest')->andReturn(['user' => ['login' => 'author']])->byDefault();
    $this->app->instance(AppService::class, $this->github);

    $this->author = User::factory()->withGitHub(7, 'Author')->create(['slack_user_id' => 'UAUTHOR']);
    $this->fallback = User::factory()->create(['slack_user_id' => 'UFALLBACK']);
    $this->repository = Repository::factory()->create(['github_full_name' => 'acme/site', 'slug' => 'acme/site', 'name' => 'site', 'default_responsible_user_id' => $this->fallback->id]);
    $task = YakTask::factory()->create(['source' => 'preview-repair', 'repo' => 'acme/site', 'pr_url' => 'https://github.com/acme/site/pull/101', 'pr_number' => 101]);
    $this->repair = PreviewRepair::factory()->for($this->repository)->create([
        'yak_task_id' => $task->id,
        'verdict' => PreviewRepairVerdict::Recipe,
        'cause' => '`.yak/preview.yml` still runs `docker build`.',
    ]);
});

function restAttachBrokenPreview(PreviewRepair $repair, string $branch, ?int $pullRequestNumber = 92): BranchDeployment
{
    $deployment = BranchDeployment::factory()->for($repair->repository)->failed()->create(['branch_name' => $branch, 'pr_number' => $pullRequestNumber]);
    $repair->deployments()->attach($deployment->id, ['failed_at' => now()]);

    return $deployment;
}

/** @return array<string, list<string>> the text and blocks of each posted message, by channel */
function restPostedToSlack(): array
{
    $posts = [];

    foreach (Http::recorded() as [$request]) {
        $posts[$request['channel']][] = json_encode([$request['text'], $request['blocks']], JSON_UNESCAPED_SLASHES);
    }

    return $posts;
}

function restSendRepairMessages(PreviewRepair $repair, string $event): void
{
    SendPreviewRepairMessagesJob::dispatchSync($repair->id, $event);
}

it('tells each author once about all their previews, and the feed about the repair', function () {
    restAttachBrokenPreview($this->repair, 'contact-page');
    restAttachBrokenPreview($this->repair, 'gdpr', 97);

    restSendRepairMessages($this->repair, 'repair_opened');

    $posts = restPostedToSlack();
    expect($posts['UAUTHOR'])->toHaveCount(1)
        ->and($posts['UAUTHOR'][0])->toContain('Your previews failed')->toContain('contact-page')->toContain('gdpr')->toContain('https://github.com/acme/site/pull/101|acme/site#101')
        ->and($posts['CFEED'][0])->toContain('Previews are broken on site')->toContain('2 previews failed')->toContain('https://github.com/acme/site/pull/101')
        ->and($this->repair->attachments()->whereNull('notified_at')->count())->toBe(0)
        ->and($this->repair->fresh()->last_notified_at)->not->toBeNull();

    restSendRepairMessages($this->repair, 'repair_opened');

    expect(restPostedToSlack()['UAUTHOR'])->toHaveCount(1);
});

it('messages only the author for a branch verdict', function () {
    $this->repair->update(['verdict' => PreviewRepairVerdict::Branch, 'cause' => 'The migration in this branch fails.']);
    restAttachBrokenPreview($this->repair, 'quote-discounts');

    restSendRepairMessages($this->repair, 'verdict');

    $posts = restPostedToSlack();
    expect(array_keys($posts))->toBe(['UAUTHOR'])
        ->and($posts['UAUTHOR'][0])->toContain('The migration in this branch fails.')->toContain('did not open a pull request')->toContain('View the preview logs');
});

it('posts an unresolved verdict only to the feed', function () {
    restAttachBrokenPreview($this->repair, 'pricing');

    foreach ([PreviewRepairVerdict::Infrastructure, PreviewRepairVerdict::Unknown] as $verdict) {
        $this->repair->update(['verdict' => $verdict]);
        restSendRepairMessages($this->repair, 'verdict');
    }

    expect(array_keys(restPostedToSlack()))->toBe(['CFEED'])
        ->and(restPostedToSlack()['CFEED'])->toHaveCount(2)
        ->and(restPostedToSlack()['CFEED'][1])->toContain('A preview failed on site and I could not fix it');
});

it('reminds the new authors and the feed with the number of new failures', function () {
    restAttachBrokenPreview($this->repair, 'pricing');

    restSendRepairMessages($this->repair, 'reminder');

    expect(restPostedToSlack()['UAUTHOR'][0])->toContain('1 more preview failed')
        ->and(restPostedToSlack()['CFEED'][0])->toContain('are still failing')->toContain('1 more preview failed');
});

it('tells the authors that their previews are rebuilding', function () {
    $deployment = restAttachBrokenPreview($this->repair, 'pricing');
    restAttachBrokenPreview($this->repair, 'left-out');

    app(PreviewRepairMessenger::class)->rebuilt($this->repair, [$deployment->id]);

    expect(array_keys(restPostedToSlack()))->toBe(['UAUTHOR'])
        ->and(restPostedToSlack()['UAUTHOR'][0])->toContain('is rebuilding')->toContain(route('deployments.show', $deployment))->not->toContain('left-out')
        ->and($this->repair->attachments()->whereNull('notified_at')->count())->toBe(2);
});

it('says when the daily limit is reached and when a repair fails its own preview', function () {
    $this->repair->task->update(['branch_name' => 'yak/preview-repair-1']);
    $deployment = BranchDeployment::factory()->for($this->repository)->failed('deploy: boom')->create(['branch_name' => 'yak/preview-repair-1']);

    app(PreviewRepairMessenger::class)->capReached($this->repository);
    app(PreviewRepairMessenger::class)->repairPreviewFailed($deployment);

    expect(restPostedToSlack()['CFEED'][0])->toContain('Preview investigations paused on site')->toContain('limit of 3 investigations')
        ->and(restPostedToSlack()['CFEED'][1])->toContain('did not start its own preview')->toContain('https://github.com/acme/site/pull/101|#101')->toContain('deploy: boom');
});

it('skips silently without slack configuration', function (string $key, array $channels) {
    config([$key => '']);
    restAttachBrokenPreview($this->repair, 'pricing');

    restSendRepairMessages($this->repair, 'repair_opened');
    app(PreviewRepairMessenger::class)->capReached($this->repository);

    expect(array_keys(restPostedToSlack()))->toBe($channels);
})->with([
    ['yak.channels.slack.bot_token', []],
    ['yak.channels.slack.feed_channel', ['UAUTHOR']],
]);

it('escapes untrusted branch names and error text', function () {
    $this->repair->update(['verdict' => PreviewRepairVerdict::Unknown, 'cause' => null, 'error_excerpt' => '<!channel> *x* <http://evil|click>']);
    restAttachBrokenPreview($this->repair, '<!channel>');

    restSendRepairMessages($this->repair, 'verdict');
    $this->repair->update(['verdict' => PreviewRepairVerdict::Branch, 'cause' => '<!here>']);
    restSendRepairMessages($this->repair, 'verdict');

    $all = implode('', array_merge(...array_values(restPostedToSlack())));
    expect($all)->not->toContain('<!channel>')
        ->not->toContain('<!here>')
        ->not->toContain('<http://evil|click>');
});

it('groups previews by the author of their pull request', function () {
    restAttachBrokenPreview($this->repair, 'pricing');
    restAttachBrokenPreview($this->repair, 'gdpr', 97);

    $recipients = app(PreviewRepairRecipients::class)->for($this->repair);

    expect($recipients)->toHaveCount(1)
        ->and($recipients->first()['user']->is($this->author))->toBeTrue()
        ->and(array_column($recipients->first()['deployments'], 'branch_name'))->toBe(['pricing', 'gdpr']);
});

it('falls back to the default responsible person', function (?int $pullRequestNumber, string $login, bool $githubFails) {
    $github = Mockery::mock(AppService::class);
    $expectation = $github->shouldReceive('getPullRequest')->times($pullRequestNumber === null ? 0 : 1);
    $githubFails ? $expectation->andThrow(new RuntimeException('rate limited')) : $expectation->andReturn(['user' => ['login' => $login]]);
    $this->app->instance(AppService::class, $github);
    restAttachBrokenPreview($this->repair, 'pricing', $pullRequestNumber);

    expect(app(PreviewRepairRecipients::class)->for($this->repair)->sole()['user']->is($this->fallback))->toBeTrue();
})->with([
    'no pull request' => [null, 'author', false],
    'GitHub fails' => [92, 'author', true],
    'author without a linked account' => [92, 'stranger', false],
]);

it('leaves out people who turned direct messages off', function () {
    $this->fallback->update(['direct_messages_enabled' => false]);
    restAttachBrokenPreview($this->repair, 'scratch', null);

    expect(app(PreviewRepairRecipients::class)->for($this->repair))->toBeEmpty();
});
