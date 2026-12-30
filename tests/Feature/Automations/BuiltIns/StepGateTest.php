<?php

use App\DataTransferObjects\ConnectionAnswer;
use App\Enums\BuiltInAutomation;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\PrReview;
use App\Models\PrTeammateReviewThread;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\Steps\CiTimingStep;
use App\Services\Automations\Steps\ReviewFeedbackStep;
use App\Services\Automations\Steps\StepFailed;
use App\Services\Automations\Steps\WorkItem;
use App\Services\Connections\ConnectionCaller;

require_once __DIR__ . '/cases.php';

function builtInsAreaGate(array $steps, string $repository = 'acme/api', bool $isDryRun = false): object
{
    return app(AutomationStepGate::class)->run(new Automation(['steps' => $steps]), $repository, $isDryRun);
}

it('starts the agent only when the steps find something', function (): void {
    builtInsAreaCases($this, [
        'lets the agent run when the automation has no steps' => [function (?array $steps): void {
            $result = app(AutomationStepGate::class)->run(new Automation(['steps' => $steps]), 'acme/missing', false);

            expect($result)->shouldRun->toBeTrue()->payload->toBeNull()->say->toBe('');
        }, ['none' => [null], 'an empty list' => [[]]]],

        'does not start the agent for a repository or a step it does not know' => [function (): void {
            Repository::factory()->create(['slug' => 'acme/api']);

            expect(builtInsAreaGate([['step' => 'review_feedback']], 'acme/missing'))->shouldRun->toBeFalse()->say->toBe('Yak does not know the repository acme/missing.')
                ->and(builtInsAreaGate([['step' => 'made_up']]))->shouldRun->toBeFalse()->say->toBe('There is no step named made_up.')->hasFailed->toBeFalse()
                ->and(builtInsAreaGate([['step' => 'connection_check', 'settings' => ['connection_id' => 1, 'tool' => 'x', 'path' => 'y']]]))->shouldRun->toBeFalse()->say->toBe('The check has no connection, tool or path to read.')->hasFailed->toBeFalse();
        }],

        'turns the items of the steps into the payload of the run, and says each sentence once' => [function (): void {
            Repository::factory()->create(['slug' => 'acme/api']);
            $step = Mockery::mock(CiTimingStep::class);
            $step->shouldReceive('defaults')->andReturn(['limit' => 5]);
            $step->shouldReceive('items')->withArgs(fn (Repository $repository, array $settings, bool $isDryRun): bool => $settings === ['limit' => 2] && $isDryRun)
                ->andReturnUsing(function (Repository $repository, array $settings, bool $isDryRun, Closure $say): array {
                    $say('Looked.');

                    return [new WorkItem('k1', 'First', null)];
                });
            $this->app->instance(CiTimingStep::class, $step);
            $entry = ['step' => 'ci_timing', 'settings' => ['limit' => 2]];

            $one = builtInsAreaGate([$entry], isDryRun: true);
            $two = builtInsAreaGate([$entry, $entry], isDryRun: true);

            expect($one)->shouldRun->toBeTrue()->say->toBe('The steps found 1 item.')->payload->toStartWith('```')->toContain('"title": "First"')
                ->and($two->say)->toBe('The steps found 2 items.');
        }],

        'says why the steps found nothing' => [function (array $sentences, string $say): void {
            Repository::factory()->create(['slug' => 'acme/api']);
            $step = Mockery::mock(CiTimingStep::class);
            $step->shouldReceive('defaults')->andReturn([]);
            $step->shouldReceive('items')->andReturnUsing(function (Repository $repository, array $settings, bool $isDryRun, Closure $say) use ($sentences): array {
                array_map($say, $sentences);

                return [];
            });
            $this->app->instance(CiTimingStep::class, $step);

            expect(builtInsAreaGate([['step' => 'ci_timing'], ['step' => 'ci_timing']]))->shouldRun->toBeFalse()->payload->toBeNull()->say->toBe($say);
        }, [
            'silent steps' => [[], 'The steps found nothing to work on.'],
            'the same sentence twice' => [['Nothing slow.'], 'Nothing slow.'],
        ]],

        'stops with a failure when a step fails' => [function (Throwable $exception, string $say): void {
            Repository::factory()->create(['slug' => 'acme/api']);
            $step = Mockery::mock(ReviewFeedbackStep::class);
            $step->shouldReceive('defaults')->andReturn([]);
            $step->shouldReceive('items')->andThrow($exception);
            $this->app->instance(ReviewFeedbackStep::class, $step);

            expect(builtInsAreaGate([['step' => 'review_feedback']]))->shouldRun->toBeFalse()->hasFailed->toBeTrue()->say->toBe($say);
        }, [
            'a failure the step explains' => [new StepFailed('The script broke.'), 'The script broke.'],
            'an unexpected error' => [new RuntimeException('secret detail'), 'The step "review_feedback" failed, so nothing started.'],
        ]],

        'runs the steps of a built-in job on real feedback' => [function (): void {
            Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'pr_review_enabled' => true]);
            $automation = app(BuiltInAutomations::class)->row(BuiltInAutomation::TunePrReviews);
            $pullRequest = ['repo' => 'acme/api', 'pr_number' => 42, 'pr_url' => 'https://github.com/acme/api/pull/42'];
            PrReview::factory()->create([...$pullRequest, 'submitted_at' => now()->subDays(6), 'created_at' => now()->subDays(6)]);
            PrTeammateReviewThread::factory()->create([...$pullRequest, 'review_state' => 'changes_requested', 'file_path' => 'app/A.php', 'line_number' => 4, 'commented_at' => now()->subDays(5)]);

            $result = app(AutomationStepGate::class)->run($automation, 'acme/api', false);

            expect($result)->shouldRun->toBeTrue()->say->toBe('The steps found 1 item.')->payload->toContain('Tune Yak checks');
        }],

        'runs a check step as the person the automation acts for, whatever the card says' => [function (): void {
            $owner = User::factory()->create();
            $connection = Connection::factory()->create(['tools' => [['name' => 'report', 'annotations' => ['readOnlyHint' => true]]]]);
            Repository::factory()->create(['slug' => 'acme/api']);
            $calledAs = null;
            $caller = Mockery::mock(ConnectionCaller::class);
            $caller->shouldReceive('call')->once()->andReturnUsing(function (Connection $called, ?User $as) use (&$calledAs): ConnectionAnswer {
                $calledAs = $as;

                return new ConnectionAnswer('{"total": 5}', false);
            });
            $this->app->instance(ConnectionCaller::class, $caller);
            $automation = new Automation(['created_by_user_id' => $owner->id, 'steps' => [['step' => 'connection_check', 'settings' => ['connection_id' => $connection->id, 'tool' => 'report', 'path' => 'total', 'as_user_id' => User::factory()->create()->id]]]]);

            $result = app(AutomationStepGate::class)->run($automation, 'acme/api', false);

            expect($calledAs?->id)->toBe($owner->id)->and($result->shouldRun)->toBeTrue();
        }],
    ]);
});
