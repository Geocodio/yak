<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../../Support/LiveQuestionHelpers.php';
require_once __DIR__ . '/../../../Support/RecapHelpers.php';

/**
 * A thread Priya started and Jonas can see, with an idle head task.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function notesWorld(): array
{
    [$thread] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id])->save();
    app(ThreadParticipants::class)->record($thread, $priya);

    return [$thread->refresh(), $priya, $jonas];
}

/**
 * The request body the Files view sends for a range of lines.
 *
 * @param  list<string>  $lines
 * @return array<string, mixed>
 */
function notePayload(string $body = 'Use the shared formatDate helper here.', int $startLine = 22, array $lines = ["toLocaleDateString('en-US', {", '  month: "short",', '})'], string $path = 'resources/js/board/DealCard.tsx', string $repo = 'acme/widgets', string $side = 'new'): array
{
    return [
        'body' => $body,
        'surface' => 'code',
        'anchor' => ['repo' => $repo, 'path' => $path, 'side' => $side, 'startLine' => $startLine, 'endLine' => $startLine + count($lines) - 1, 'lines' => $lines],
    ];
}

function postNote(Thread $thread, User $author, ?array $payload = null)
{
    return test()->actingAs($author)->postJson(route('threads.notes.store', $thread), $payload ?? notePayload());
}

/**
 * The same world with every runner command faked, for tests that start turns.
 *
 * @return array{0: Thread, 1: User, 2: User}
 */
function notesWorldWithRunner(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel', 'setEffort', 'steer', 'interrupt')->byDefault();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();

    return notesWorld();
}

function sendNotes(Thread $thread, User $sender, ?string $sendKey = null)
{
    return test()->actingAs($sender)->postJson(route('threads.notes.send', $thread), ['send_key' => $sendKey ?? (string) Str::uuid()]);
}

function reportNote(Thread $thread, array $input): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', 'report_note_outcome', $input));
}
