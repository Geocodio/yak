<?php

use App\Http\Resources\ThreadReviewAddressData;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadArtifacts;

require_once __DIR__ . '/../../../Support/ReviewAddressHelpers.php';

beforeEach(function (): void {
    ['thread' => $this->thread, 'jane' => $this->jane] = addressScenario();
    $this->task = $this->thread->pullRequestTask();
    $this->collected = [];
    $this->mock(ThreadArtifacts::class)->shouldReceive('collectShared')->andReturnUsing(function (Thread $thread, array $names): void {
        $this->collected = [...$this->collected, ...$names];
    });
    $this->cards = app(ReviewQuestionCards::class);
});

/** @return array<string, mixed> */
function fileStep(string $question, string $preview = ''): array
{
    return ['header' => 'Export', 'question' => $question, 'item' => 'finding:1', 'pr' => 214, 'options' => [
        ['label' => 'Stream it', 'recommended' => true, 'preview' => $preview],
        ['label' => 'Leave it'],
    ]];
}

/** @return list<array<string, mixed>> */
function fileSteps(Thread $thread, User $viewer): array
{
    return ThreadReviewAddressData::for($thread, $viewer, [])['questions']['steps'];
}

it('gives the question and each option their own files, reads them before the length limit and names a missing one', function (): void {
    $flow = Artifact::factory()->shared('flow.png')->create(['yak_task_id' => $this->task->id]);
    Artifact::factory()->shared('stream.png')->create(['yak_task_id' => $this->task->id]);
    $missing = [];

    $this->cards->ask($this->thread, null, [fileStep(str_repeat('Why? ', 140) . "\n\n![Today's flow](flow.png)", "**Fast** and small.\n\n![Streamed export](stream.png)")]);
    expect($this->collected)->toBe(['flow.png', 'stream.png']);
    $this->cards->ask($this->thread, null, [fileStep('Which way?', '![Nope](nothing.png)')], $missing);
    [$first, $second] = fileSteps($this->thread, $this->jane);

    expect(mb_strlen($first['question']))->toBeLessThan(700)
        ->and($first['question'])->not->toContain('![')
        ->and($first['context'])->toHaveCount(1)
        ->and($first['context'][0])->toMatchArray(['id' => $flow->public_id, 'name' => 'flow.png', 'alt' => "Today's flow", 'kind' => 'image'])
        ->and($first['options'][0]['attachments'])->toHaveCount(1)
        ->and($first['options'][0]['attachments'][0]['alt'])->toBe('Streamed export')
        ->and($first['options'][0]['previewHtml'])->toContain('<strong>Fast</strong>')
        ->and($first['options'][1])->toMatchArray(['attachments' => [], 'previewHtml' => null])
        ->and($missing)->toBe(['nothing.png'])
        ->and($second['options'][0]['attachments'])->toBe([]);
});

it('keeps the stored file when a newer one of the same name is shared, and shows a deleted one as missing', function (): void {
    $file = Artifact::factory()->shared('flow.png')->create(['yak_task_id' => $this->task->id]);
    $this->cards->ask($this->thread, null, [fileStep("Which?\n\n![Flow](flow.png)")]);
    Artifact::factory()->shared('flow.png')->create(['yak_task_id' => $this->task->id]);

    expect(fileSteps($this->thread, $this->jane)[0]['context'][0]['id'])->toBe($file->public_id);

    $file->delete();

    expect(fileSteps($this->thread, $this->jane)[0]['context'][0])->toMatchArray(['id' => $file->public_id, 'alt' => 'Flow', 'kind' => 'file', 'missing' => true]);
});

it('shows an HTML report as a file tile in a thread with public repository limits', function (): void {
    Artifact::factory()->shared('report.html')->create(['yak_task_id' => $this->task->id]);
    $this->cards->ask($this->thread, null, [fileStep("Which?\n\n![Report](report.html)")]);
    expect(fileSteps($this->thread, $this->jane)[0]['context'][0]['kind'])->toBe('report');

    Thread::query()->whereKey($this->thread->id)->update(['has_public_repo_limits' => true]);

    expect(fileSteps($this->thread->refresh(), $this->jane)[0]['context'][0]['kind'])->toBe('file');
});
