<?php

use App\DataTransferObjects\ClarificationQuestion;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunFollowUpJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\ClarificationMessage;
use App\Services\ThreadBuilder;
use Illuminate\Support\Facades\Queue;

function reviewsG5Answer(YakTask $task, string $by = 'Dana', string $choice = 'Small'): bool
{
    return app(ClarificationAnswerSubmitter::class)->submit($task, ['scope' => ['choices' => [$choice], 'other' => null]], null, $by, 'dashboard');
}

function reviewsG5Form(YakTask $task): string
{
    return route('threads.show', Thread::query()->find($task->thread_id)) . '#card-question';
}

it('takes the first answer of a round, tells the channel and starts the job that asked, not as a retry', function (): void {
    Queue::fake();
    $task = YakTask::factory()->withClarificationQuestions()->create(['source' => 'linear', 'mode' => TaskMode::Fix, 'attempts' => 1]);

    expect(reviewsG5Answer($task))->toBeTrue()
        ->and(reviewsG5Answer($task->fresh(), 'B', 'Large'))->toBeFalse();

    $task->refresh();
    expect($task->status)->toBe(TaskStatus::Pending)
        ->and($task->clarification_expires_at)->toBeNull()
        ->and($task->clarificationAnswersAwaitingResume()['answers']['scope']['choices'])->toBe(['Small'])
        ->and($task->clarificationAnswersAwaitingResume()['answered_by'])->toBe('Dana');
    Queue::assertPushed(RunYakJob::class, 1);
    Queue::assertPushed(SendNotificationJob::class, fn ($job) => $job->type === NotificationType::Progress && $job->message === 'Got your answers, continuing.');

    expect((new RunYakJob($task))->claimTask())->toBeTrue()
        ->and($task->refresh()->attempts)->toBe(1)
        ->and(app(ThreadBuilder::class)->build($task)->filter(fn ($entry) => str_starts_with($entry->text, 'Retried')))->toBeEmpty();
});

it('lets the lost-pending sweep start a resume whose job never ran', function (TaskMode $mode, string $job): void {
    Queue::fake();
    $task = YakTask::factory()->withClarificationQuestions()->create(['mode' => $mode, 'started_at' => now()->subHour()]);

    reviewsG5Answer($task);
    Queue::assertPushed($job);
    expect($task->fresh()->started_at)->toBeNull();

    Queue::fake();
    $this->travel(15)->minutes();
    $this->artisan('yak:reap-lost-pending', ['--minutes' => 10])->assertSuccessful();

    Queue::assertPushed($job, fn ($pushed) => $pushed->task->id === $task->id);
})->with([
    'fix' => [TaskMode::Fix, RunYakJob::class],
    'research' => [TaskMode::Research, ResearchYakJob::class],
]);

it('resumes a follow-up with its own job and leaves it out of the lost-pending sweep', function (): void {
    Queue::fake();
    $startedAt = now()->subHour()->startOfSecond();
    $task = YakTask::factory()->withClarificationQuestions()->create(['parent_task_id' => YakTask::factory(), 'started_at' => $startedAt, 'attempts' => 1]);

    reviewsG5Answer($task);

    Queue::assertPushed(RunFollowUpJob::class);
    expect($task->fresh()->started_at->equalTo($startedAt))->toBeTrue()
        ->and($task->fresh()->attempts)->toBe(1)
        ->and($task->fresh()->dispatched_at)->toBeNull();
});

it('asks one question inline with numbered options in Slack and Linear', function (): void {
    foreach (['slack', 'linear'] as $source) {
        $task = YakTask::factory()->create(['source' => $source]);
        $question = sampleQuestion('scope', ['Small', 'Large']);
        $task->recordClarificationRound([new ClarificationQuestion($question->id, $question->header, "Which scope?\n\n![Flow today](flow.png)", $question->options)], 'Summary');

        expect(ClarificationMessage::answersInline($task->fresh()))->toBeTrue()
            ->and(ClarificationMessage::asked($task->fresh()))
            ->toStartWith("Which scope?\n1. Small: Use Small.\n2. Large: Use Large.")
            ->toContain('or write your own answer')
            ->not->toContain('flow.png');
    }

    $rounds = $task->fresh()->clarificationRounds();
    $rounds[0]['questions'][0]['options'][1]['description'] = '';
    $task->update(['clarification_rounds' => $rounds]);

    expect(ClarificationMessage::asked($task->fresh()))->toContain("1. Small: Use Small.\n2. Large\n");
});

it('links to the form for several questions, and always from GitHub and the dashboard', function (): void {
    $several = YakTask::factory()->create(['source' => 'slack', 'clarification_expires_at' => now()->addDays(4)]);
    $several->recordClarificationRound([sampleQuestion('scope'), sampleQuestion('data')], 'Summary');
    $several->refresh();

    expect(ClarificationMessage::answersInline($several))->toBeFalse()
        ->and(ClarificationMessage::asked($several))->toBe('I have 2 questions before I can continue: Scope, Data. Answer them here: ' . reviewsG5Form($several));

    foreach ([ClarificationMessage::asked($several), ClarificationMessage::pointToForm($several), ClarificationMessage::reminder($several)] as $message) {
        expect($message)->not->toContain('—');
    }

    $private = Repository::factory()->create()->slug;

    foreach (['github', 'dashboard'] as $source) {
        $task = YakTask::factory()->create(['source' => $source, 'repo' => $private]);
        $task->recordClarificationRound([sampleQuestion('scope')], 'Summary');

        expect(ClarificationMessage::asked($task->fresh()))->toBe('I have a question before I can continue: Scope. Answer it here: ' . reviewsG5Form($task));
    }

    $followUp = YakTask::factory()->create(['source' => 'github', 'repo' => $private, 'parent_task_id' => $several->id, 'thread_id' => $several->thread_id]);

    expect(ClarificationMessage::formLink($followUp))->toBe(reviewsG5Form($several));
});

it('gives no form link on the GitHub road of a public repository', function (): void {
    $task = YakTask::factory()->create(['source' => 'github', 'repo' => Repository::factory()->public()->create()->slug]);
    $task->recordClarificationRound([sampleQuestion('scope')], 'Summary');
    $task->refresh();

    expect(ClarificationMessage::formLink($task))->toBeNull()
        ->and(ClarificationMessage::formLink($task, onGitHub: false))->toBe(reviewsG5Form($task))
        ->and(ClarificationMessage::asked($task))->toBe('I have a question before I can continue: Scope. Answer it in Yak.')
        ->and(ClarificationMessage::pointToForm($task))->toBe('Please answer the question in Yak.');
});

it('points to the form with wording that fits the number of questions', function (): void {
    $pointers = [];

    foreach ([0, 1, 3] as $count) {
        $task = YakTask::factory()->create(['source' => 'slack', 'status' => TaskStatus::AwaitingClarification]);
        if ($count > 0) {
            $task->recordClarificationRound(array_map(fn (int $index) => sampleQuestion("q{$index}"), range(1, $count)), 'Summary');
        }
        $pointers[$count] = str_replace(reviewsG5Form($task), '{link}', ClarificationMessage::pointToForm($task->fresh()));
    }

    expect($pointers)->toBe([
        0 => 'Please answer on the thread: {link}',
        1 => 'Please answer the question on the form: {link}',
        3 => 'There are 3 questions, so please answer them together on the form: {link}',
    ]);
});
