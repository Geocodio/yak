<?php

use App\Http\Resources\ThreadReviewAddressData;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Reviews\ReviewQuestionCards;
use App\Services\Threads\ThreadArtifacts;
use App\Support\QuestionAttachments;
use Illuminate\Support\Facades\Http;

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
function attachmentStep(string $question, string $preview = ''): array
{
    return ['header' => 'Export', 'question' => $question, 'item' => 'finding:1', 'pr' => 214, 'options' => [
        ['label' => 'Stream it', 'recommended' => true, 'preview' => $preview],
        ['label' => 'Leave it'],
    ]];
}

/** @return array<string, mixed> */
function askedStep(Thread $thread, User $viewer): array
{
    return ThreadReviewAddressData::for($thread, $viewer, [])['questions']['steps'][0];
}

it('keeps the image of a 700 character question, because the reference is read before the limit', function (): void {
    $file = Artifact::factory()->shared('flow.png')->create(['yak_task_id' => $this->task->id]);

    $this->cards->ask($this->thread, null, [attachmentStep(str_repeat('Why? ', 140) . "\n\n![Today's flow](flow.png)")]);

    $step = askedStep($this->thread, $this->jane);
    expect($this->collected)->toBe(['flow.png'])
        ->and(mb_strlen($step['question']))->toBeLessThan(700)
        ->and($step['question'])->not->toContain('![')
        ->and($step['context'])->toHaveCount(1)
        ->and($step['context'][0])->toMatchArray(['id' => $file->public_id, 'name' => 'flow.png', 'alt' => "Today's flow", 'kind' => 'image']);
});

it('gives an option its own attachments and preview text', function (): void {
    Artifact::factory()->shared('stream.png')->create(['yak_task_id' => $this->task->id]);

    $this->cards->ask($this->thread, null, [attachmentStep('Which way?', "**Fast** and small.\n\n![Streamed export](stream.png)")]);

    $option = askedStep($this->thread, $this->jane)['options'][0];
    expect($option['attachments'])->toHaveCount(1)->and($option['attachments'][0]['alt'])->toBe('Streamed export')
        ->and($option['previewHtml'])->toContain('<strong>Fast</strong>')
        ->and(askedStep($this->thread, $this->jane)['options'][1])->toMatchArray(['attachments' => [], 'previewHtml' => null]);
});

it('names a file that is not shared and still asks the question', function (): void {
    $missing = [];

    $this->cards->ask($this->thread, null, [attachmentStep('Which way?', '![Nope](nothing.png)')], $missing);

    expect($missing)->toBe(['nothing.png'])
        ->and(askedStep($this->thread, $this->jane)['options'][0]['attachments'])->toBe([]);
});

it('keeps the stored file when a newer file of the same name is shared later', function (): void {
    $first = Artifact::factory()->shared('flow.png')->create(['yak_task_id' => $this->task->id]);
    $this->cards->ask($this->thread, null, [attachmentStep("Which?\n\n![Flow](flow.png)")]);
    Artifact::factory()->shared('flow.png')->create(['yak_task_id' => $this->task->id]);

    expect(askedStep($this->thread, $this->jane)['context'][0]['id'])->toBe($first->public_id);
});

it('shows a deleted file as missing', function (): void {
    $file = Artifact::factory()->shared('flow.png')->create(['yak_task_id' => $this->task->id]);
    $this->cards->ask($this->thread, null, [attachmentStep("Which?\n\n![Flow](flow.png)")]);
    $file->delete();

    expect(askedStep($this->thread, $this->jane)['context'][0])->toMatchArray(['id' => $file->public_id, 'alt' => 'Flow', 'kind' => 'file', 'missing' => true]);
});

it('shows an HTML report as a file tile in a thread with public repository limits', function (): void {
    Artifact::factory()->shared('report.html')->create(['yak_task_id' => $this->task->id]);
    $this->cards->ask($this->thread, null, [attachmentStep("Which?\n\n![Report](report.html)")]);

    expect(askedStep($this->thread, $this->jane)['context'][0]['kind'])->toBe('report');

    Thread::query()->whereKey($this->thread->id)->update(['has_public_repo_limits' => true]);

    expect(askedStep($this->thread->refresh(), $this->jane)['context'][0]['kind'])->toBe('file');
});

it('makes no outside call when the page is built', function (): void {
    Http::preventStrayRequests();
    Artifact::factory()->shared('flow.png')->create(['yak_task_id' => $this->task->id]);
    $this->cards->ask($this->thread, null, [attachmentStep("Which?\n\n![Flow](flow.png)")]);

    expect(askedStep($this->thread, $this->jane)['context'])->toHaveCount(1);
});

it('reads references the way the thread questions do', function (): void {
    expect(QuestionAttachments::references('Look ![A](.yak-artifacts/shared/a.png)'))->toBe([['alt' => 'A', 'name' => 'a.png']]);
});
