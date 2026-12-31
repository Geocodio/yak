<?php

use App\Enums\BuiltInAutomation;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\FlakyTestClaim;
use App\Models\Observation;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\BuiltInStarter;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/cases.php';

it('starts the work of a built-in job as a thread', function (): void {
    builtInsAreaCases($this, [
        'starts a thread for a built-in job whose task keeps the source that the rules key on' => [function (BuiltInAutomation $builtIn, ThreadSource $threadSource, string $job): void {
            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            $person = User::factory()->create();

            $task = app(BuiltInStarter::class)->start($builtIn, 'acme/api', TaskMode::Fix, 'Do the work', "{$builtIn->value}-1", ['a' => 1], 'https://example.test/1', $person, $person->name);

            $thread = $task->thread()->firstOrFail();
            expect($task->fresh())->source->toBe($builtIn->value)->external_id->toBe("{$builtIn->value}-1")->external_url->toBe('https://example.test/1')
                ->responsible_user_id->toBe($person->id)->responsible_name->toBe($person->name)->started_by_user_id->toBeNull()
                ->and(json_decode((string) $task->context, true))->toBe(['a' => 1])
                ->and($thread->source)->toBe($threadSource)
                ->and($thread->created_by_user_id)->toBeNull()
                ->and(AutomationRun::query()->sole()->thread_id)->toBe($thread->id);
            Queue::assertPushed($job, fn ($pushed): bool => $pushed->task->is($task));
        }, [
            'CI' => [BuiltInAutomation::CiFailures, ThreadSource::Github, RunYakJob::class],
            'flaky' => [BuiltInAutomation::FlakyTests, ThreadSource::Github, RunYakJob::class],
            'Sentry' => [BuiltInAutomation::SentryIssues, ThreadSource::Sentry, RunYakJob::class],
            'preview' => [BuiltInAutomation::PreviewRepairs, ThreadSource::PreviewRepair, RunYakJob::class],
            'review tuning' => [BuiltInAutomation::TunePrReviews, ThreadSource::Automation, ResearchYakJob::class],
        ]],

        'keeps the first turn back when the caller starts it after its own transaction' => [function (): void {
            ClaudeAccount::factory()->system()->create(['is_default' => true]);

            $task = app(BuiltInStarter::class)->start(BuiltInAutomation::CiFailures, 'acme/api', TaskMode::Fix, 'Fix CI', 'ci-1', '{"cut":', launches: false);
            Queue::assertNothingPushed();
            expect($task->fresh()->context)->toBe('{"cut":');

            app(BuiltInStarter::class)->launch($task);
            Queue::assertPushed(RunYakJob::class, 1);
        }],

        'starts nothing, and says so, when no Claude account can run the work' => [function (): void {
            $task = app(BuiltInStarter::class)->start(BuiltInAutomation::PreviewRepairs, 'acme/api', TaskMode::Fix, 'Fix it', 'preview-1', []);

            expect($task)->toBeNull()
                ->and(YakTask::query()->count())->toBe(0)
                ->and(Observation::query()->where('kind', 'preview_repair.no_account')->sole()->subject)->toBe('preview-1');
        }],

        'leaves no thread, task or run behind when the claim fails' => [function (): void {
            ClaudeAccount::factory()->system()->create(['is_default' => true]);

            expect(fn () => app(BuiltInStarter::class)->start(BuiltInAutomation::FlakyTests, 'acme/api', TaskMode::Fix, 'Fix it', 'flaky-1', [], claim: fn () => throw new RuntimeException('lost')))->toThrow(RuntimeException::class, 'lost');

            expect(YakTask::query()->count())->toBe(0)->and(AutomationRun::query()->count())->toBe(0);
        }],

        'passes the source, external id, context, responsible person and claim of a built-in job to the thread of a person' => [function (): void {
            $user = User::factory()->create();
            ClaudeAccount::factory()->default()->create(['owner_user_id' => $user->id]);
            config(['yak.default_model' => 'opus']);
            $start = fn (Closure $claim) => app(ThreadStarter::class)->start(
                $user, 'acme/api', TaskMode::Fix, 'Fix flaky test: AlphaTest', null, null,
                source: ThreadSource::Automation, taskSource: 'flaky-test', externalId: 'flaky-test:commit:abc', context: ['commit_sha' => 'abc'], responsible: $user, claim: $claim,
            );

            $thread = $start(fn (YakTask $task) => FlakyTestClaim::create(['repo' => 'acme/api', 'test_class' => 'AlphaTest', 'yak_task_id' => $task->id, 'created_at' => now()]));

            $task = $thread->tasks()->sole();
            expect($task)->source->toBe('flaky-test')->external_id->toBe('flaky-test:commit:abc')->responsible_user_id->toBe($user->id)->responsible_name->toBe($user->name)
                ->and(json_decode((string) $task->context, true))->toBe(['commit_sha' => 'abc'])
                ->and($thread->source)->toBe(ThreadSource::Automation)
                ->and(FlakyTestClaim::query()->sole()->yak_task_id)->toBe($task->id);
            Queue::assertPushed(RunYakJob::class, fn (RunYakJob $job): bool => $job->task->is($task));

            expect(fn () => $start(fn () => throw new RuntimeException('lost the race')))->toThrow(RuntimeException::class, 'lost the race');
            expect(YakTask::query()->count())->toBe(1);

            $plain = app(ThreadStarter::class)->start($user, 'acme/api', TaskMode::Fix, 'Fix the login bug', null, null)->tasks()->sole();
            expect($plain)->source->toBe('dashboard')->external_id->toStartWith('DASH-')->context->toBeNull()->responsible_user_id->toBeNull();
        }],
    ], function (): void {
        Queue::fake();
        Repository::factory()->create(['slug' => 'acme/api']);
    });
});
