<?php

use App\Ai\Agents\TaskDescriptionSummarizer;
use App\Jobs\SummarizeTaskDescriptionJob;
use App\Models\YakTask;
use App\Services\TaskDescriptionSummary;
use Illuminate\Support\Facades\Queue;

test('only a long description is summarized', function () {
    Queue::fake([SummarizeTaskDescriptionJob::class]);

    YakTask::factory()->create(['description' => str_repeat('a', TaskDescriptionSummary::THRESHOLD - 1)]);
    Queue::assertNotPushed(SummarizeTaskDescriptionJob::class);

    YakTask::factory()->create(['description' => str_repeat('word ', 300)]);
    Queue::assertPushed(SummarizeTaskDescriptionJob::class, 1);
});

test('the job stores a trimmed summary of at most 500 characters, or nothing', function (bool $enabled, string|Closure $answer, ?string $stored) {
    $task = YakTask::factory()->create(['description' => 'Fix the login bug']);
    config()->set('yak.description_summarizer.enabled', $enabled);
    TaskDescriptionSummarizer::fake($answer instanceof Closure ? $answer : [$answer]);

    app()->call([new SummarizeTaskDescriptionJob($task), 'handle']);

    expect($task->fresh()->description_summary)->toBe($stored);
})->with([
    'an answer' => [true, "  A short summary\n", 'A short summary'],
    'a long answer' => [true, str_repeat('é', 501), str_repeat('é', 500)],
    'an empty answer' => [true, '  ', null],
    'the provider fails' => [true, fn () => throw new RuntimeException('down'), null],
    'switched off' => [false, 'A short summary', null],
]);
