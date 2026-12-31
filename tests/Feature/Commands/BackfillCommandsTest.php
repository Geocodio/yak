<?php

use App\Channels\GitHub\AppService;
use App\Jobs\BackfillPullRequestDescriptionJob;
use App\Jobs\BackfillPullRequestDescriptionsJob;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery\MockInterface;

function linearImageMarkup(): string
{
    return '<linear-image>' . json_encode(['type' => 'image', 'attrs' => ['src' => 'https://uploads.linear.app/w/o/one?signature=expired', 'alt' => 'junk.png']]) . '</linear-image>';
}

describe('Linear images', function () {
    beforeEach(function () {
        Storage::fake('artifacts');
        enableLinearChannel();
        linearConnection();
        $image = imagecreatetruecolor(2, 2);
        ob_start();
        imagepng($image);
        Http::fake(['uploads.linear.app/*' => Http::response((string) ob_get_clean())]);
    });

    it('stores the image once and cleans the task and the messages of the thread', function () {
        $description = 'Junk piles up. ' . linearImageMarkup();
        $task = YakTask::factory()->create(['source' => 'linear', 'description' => $description]);
        $run = TaskRun::factory()->create(['yak_task_id' => $task->id]);
        $message = fn (string $text): ThreadTurnMessage => ThreadTurnMessage::query()->create(['task_run_id' => $run->id, 'uuid' => (string) Str::uuid(), 'kind' => 'prompt', 'state' => 'started', 'text' => $text]);
        $prompt = $message($description);
        $other = $message('Also this ' . linearImageMarkup());

        $this->artisan('yak:backfill-linear-images')->expectsOutput("Task {$task->id}: 1 images")->expectsOutputToContain('Updated 1 Linear tasks.')->assertSuccessful();
        $this->artisan('yak:backfill-linear-images')->expectsOutputToContain('Updated 0 Linear tasks.')->assertSuccessful();

        expect($task->fresh()->description)->toBe('Junk piles up. [Image #1]')
            ->and($prompt->fresh()->text)->toBe('Junk piles up. [Image #1]')
            ->and($other->fresh()->text)->toBe('Also this [Image #1]')
            ->and(TaskAttachment::query()->where('yak_task_id', $task->id)->sole()->reference)->toBe('Image #1');
    });

    it('changes nothing on a dry run or for a task of another source', function () {
        $description = 'Junk piles up. ' . linearImageMarkup();
        $task = YakTask::factory()->create(['source' => 'linear', 'description' => $description]);
        $pasted = YakTask::factory()->create(['source' => 'slack', 'description' => $description]);

        $this->artisan('yak:backfill-linear-images --dry-run')->expectsOutputToContain('Would update 1 Linear tasks.')->assertSuccessful();

        expect($task->fresh()->description)->toBe($description)
            ->and($pasted->fresh()->description)->toBe($description)
            ->and(TaskAttachment::query()->count())->toBe(0);
        Http::assertNothingSent();
    });
});

describe('pull request descriptions', function () {
    beforeEach(function () {
        config()->set('yak.channels.github.installation_id', 77);
        Queue::fake();
        Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
        Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    });

    function yakPullRequest(string $repo, ?int $number, array $attributes = []): void
    {
        YakTask::factory()->create(['repo' => $repo, 'pr_number' => $number, 'source' => 'manual', ...$attributes]);
    }

    function liveDescriptions(array $pullRequests): void
    {
        $github = test()->mock(AppService::class);
        $github->shouldReceive('getPullRequest')->andReturnUsing(fn (int $installation, string $repo, int $number): array => $pullRequests[$number] ?? []);
        $github->shouldNotReceive('updatePullRequest');
    }

    it('lists what it would do to each pull request on a dry run and writes nothing', function () {
        yakPullRequest('acme/web', 3);
        yakPullRequest('acme/web', 4);
        yakPullRequest('acme/api', 5);
        liveDescriptions([
            3 => ['state' => 'open', 'body' => "**Source:** slack\n\n<!-- yak:description -->\nx\n<!-- /yak:description -->"],
            4 => ['state' => 'open', 'body' => "<!-- yak:header -->\nh\n<!-- /yak:header -->"],
            5 => ['state' => 'closed', 'body' => ''],
        ]);

        $this->artisan('yak:backfill-pr-descriptions --dry-run')
            ->expectsOutput('acme/api#5: closed')
            ->expectsOutput('acme/web#3: would rebuild')
            ->expectsOutput('acme/web#4: already new')
            ->expectsOutput('1 to rebuild, 1 already new, 1 closed')
            ->assertSuccessful();
        $this->artisan('yak:backfill-pr-descriptions --dry-run --repo=acme/web --pr=99')
            ->expectsOutput('acme/web#99: not a Yak pull request')
            ->expectsOutput('0 to rebuild, 0 already new, 0 closed')
            ->assertSuccessful();

        Queue::assertNothingPushed();
    });

    it('queues the fan-out for all or one repository', function (string $options, ?string $slug, string $line) {
        $this->artisan("yak:backfill-pr-descriptions {$options}")->expectsOutput($line)->assertSuccessful();

        Queue::assertPushedOn('default', BackfillPullRequestDescriptionsJob::class, fn (BackfillPullRequestDescriptionsJob $job): bool => $job->repoSlug === $slug);
        Queue::assertNotPushed(BackfillPullRequestDescriptionJob::class);
    })->with([
        ['', null, 'Queued the backfill.'],
        ['--repo=acme/web', 'acme/web', 'Queued the backfill for acme/web.'],
    ]);

    it('queues one job for one pull request', function () {
        $this->artisan('yak:backfill-pr-descriptions --repo=acme/web --pr=3')->expectsOutput('acme/web#3: queued')->assertSuccessful();

        Queue::assertPushed(BackfillPullRequestDescriptionJob::class, fn (BackfillPullRequestDescriptionJob $job): bool => $job->repoSlug === 'acme/web' && $job->prNumber === 3);
        Queue::assertNotPushed(BackfillPullRequestDescriptionsJob::class);
    });

    it('needs a repository with a pull request number', function () {
        $this->artisan('yak:backfill-pr-descriptions --pr=3')->expectsOutputToContain('--pr needs --repo.')->assertFailed();

        Queue::assertNothingPushed();
    });

    it('picks each open pull request Yak opened once', function () {
        yakPullRequest('acme/web', 1);
        yakPullRequest('acme/web', 1);
        yakPullRequest('acme/web', 2, ['pr_closed_at' => now()]);
        yakPullRequest('acme/web', 3, ['pr_merged_at' => now()]);
        yakPullRequest('acme/web', 4, ['targets_external_pr' => true]);
        yakPullRequest('acme/web', 5, ['mode' => 'review']);
        yakPullRequest('acme/web', null);
        $held = fn (string $repo, int $number, string $state) => ThreadRepository::factory()->for(Thread::factory()->create())->changes()->create(['repo' => $repo])
            ->forceFill(['pull_request_number' => $number, 'pull_request_state' => $state])->save();
        $held('acme/api', 7, 'open');
        $held('acme/api', 8, 'merged');
        $held('acme/web', 1, 'open');

        expect(BackfillPullRequestDescriptionsJob::openPullRequests())->toBe([['repo' => 'acme/api', 'number' => 7], ['repo' => 'acme/web', 'number' => 1]])
            ->and(BackfillPullRequestDescriptionsJob::openPullRequests('acme/api'))->toBe([['repo' => 'acme/api', 'number' => 7]]);
    });

    it('spaces the jobs 30 seconds apart, in the order of repository and number', function () {
        yakPullRequest('acme/web', 9);
        yakPullRequest('acme/api', 2);
        yakPullRequest('acme/web', 4);

        (new BackfillPullRequestDescriptionsJob)->handle();

        $pushed = Queue::pushed(BackfillPullRequestDescriptionJob::class)->values();
        expect($pushed->map(fn (BackfillPullRequestDescriptionJob $job): string => $job->uniqueId())->all())->toBe(['acme/api#2', 'acme/web#4', 'acme/web#9'])
            ->and($pushed->map(fn (BackfillPullRequestDescriptionJob $job) => $job->delay)->all())->toBe([0, 30, 60]);
    });

    it('queues the fan-out from its migration only in production', function () {
        $migration = require database_path('migrations/2026_12_20_000001_queue_pull_request_description_backfill.php');
        foreach (['testing', 'local', 'staging'] as $environment) {
            app()->detectEnvironment(fn (): string => $environment);
            $migration->up();
        }
        Queue::assertNothingPushed();

        app()->detectEnvironment(fn (): string => 'production');
        $migration->up();
        app()->detectEnvironment(fn (): string => 'testing');

        Queue::assertPushed(BackfillPullRequestDescriptionsJob::class, fn (BackfillPullRequestDescriptionsJob $job): bool => now()->addMinutes(5)->equalTo($job->delay));
    });

    it('does not fail the migration when the queue cannot be reached', function () {
        $migration = require database_path('migrations/2026_12_20_000001_queue_pull_request_description_backfill.php');
        $this->mock(Dispatcher::class, fn (MockInterface $mock) => $mock->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('queue down')));
        app()->detectEnvironment(fn (): string => 'production');

        try {
            $migration->up();
        } finally {
            app()->detectEnvironment(fn (): string => 'testing');
        }
    });
});
