<?php

use App\Enums\TaskStatus;
use App\Enums\TurnState;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ParseMultipartBody;

const THREAD_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
const THREAD_COMPOSER = '[data-testid="thread-composer-input"]';

/**
 * Builds a 1x1 PNG `File` in the page and fires `eventType` at `selector` carrying it, the way a
 * screenshot paste or a Finder drag arrives. The name's bytes follow the image so differently named
 * files differ in content.
 */
function threadFileEventScript(string $selector, string $eventType, string $name = 'image.png'): string
{
    $constructor = $eventType === 'paste' ? 'ClipboardEvent' : 'DragEvent';
    $property = $eventType === 'paste' ? 'clipboardData' : 'dataTransfer';
    $png = THREAD_PNG;

    return <<<JS
        (() => {
            const png = Uint8Array.from(atob('{$png}'), (c) => c.charCodeAt(0));
            const bytes = new Uint8Array([...png, ...new TextEncoder().encode('{$name}')]);
            const transfer = new DataTransfer();
            transfer.items.add(new File([bytes], '{$name}', { type: 'image/png' }));
            const target = document.querySelector('{$selector}');
            const fire = (type) => target.dispatchEvent(new {$constructor}(type, { {$property}: transfer, bubbles: true, cancelable: true }));
            if ('{$eventType}' === 'drop') {
                fire('dragenter');
                fire('dragover');
            }
            fire('{$eventType}');
        })()
        JS;
}

/**
 * A thread the signed-in person drives, idle, with one finished task.
 *
 * @param  array<string, mixed>  $threadAttributes
 * @return array{0: Thread, 1: YakTask}
 */
function attachmentsThread(array $threadAttributes = []): array
{
    $thread = Thread::factory()->create(['created_by_user_id' => auth()->id(), 'owner_user_id' => auth()->id(), ...$threadAttributes]);
    $task = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => $thread->repo, 'status' => TaskStatus::Success, 'pr_url' => null]);

    return [$thread, $task];
}

beforeEach(function () {
    Storage::fake('artifacts');
    app(HttpKernel::class)->prependMiddleware(ParseMultipartBody::class);
    $this->actingAs(User::factory()->create());
});

it('uploads the attachments with the message and clears the draft', function () {
    [$thread] = attachmentsThread(['blocked_reason' => 'waiting_for_account']);
    TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->first()->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::WaitingForAccount]);

    $page = visit(route('threads.show', $thread));
    waitUntilPresent($page, THREAD_COMPOSER);
    $page->typeSlowly(THREAD_COMPOSER, 'The legend in', 5);
    $page->script(threadFileEventScript(THREAD_COMPOSER, 'paste', 'chart.png'));
    $page->typeSlowly(THREAD_COMPOSER, 'overlaps the axis', 5);
    $page->click('[data-testid="thread-send"]')
        ->assertMissing('[data-testid="draft-attachment"]');

    // The message waits in the queued list once the server has stored it.
    waitUntilPresent($page, '[data-testid="thread-queued-messages"]');

    $message = PendingSteeringMessage::sole();

    expect($message->text)->toBe('The legend in [Image #1] overlaps the axis')
        ->and($message->attachments)->toHaveCount(1)
        ->and($message->attachments->first()->original_name)->toBe('chart.png')
        ->and($message->attachments->first()->reference)->toBe('Image #1');
});
