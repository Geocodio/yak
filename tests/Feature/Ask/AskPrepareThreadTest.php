<?php

use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ask\AskSessions;
use App\Services\Ask\AskTools;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/AskHelpers.php';

beforeEach(function (): void {
    askWorld();
    $this->person = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);
});

const PREPARED = ['title' => 'Search the docs', 'description' => 'Use full-text search.', 'repository' => 'acme/app', 'kind' => 'fix'];

/**
 * @param  array<string, mixed>  $input
 * @return array<string, mixed> what Claude gets back
 */
function askToPrepare(User $person, array $input): array
{
    $session = askSessionOf($person);
    $callId = (string) Str::uuid();
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => $callId, 'tool' => AskTools::PREPARE_THREAD, 'input' => $input]);

    return collect(askCommandsTo($session, 'tool_result'))->firstWhere('call_id', $callId);
}

test('a prepared thread waits in its answer, encrypted, and nothing starts', function (): void {
    $message = askYak($this->person, 'Make a thread for that');
    $answer = askToPrepare($this->person, [...PREPARED, 'description' => 'Use ghp_abcdefghijklmnopqrstuvwxyz0123456789.']);
    askClaudeSays(askSessionOf($this->person), askClaudeAnswers('The thread is ready.'));

    expect($answer['is_error'])->toBeFalse()
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(0)
        ->and(DB::table('ask_messages')->value('thread_draft'))->not->toContain('Search');
    $this->actingAs($this->person)->getJson('/ask/messages')
        ->assertJsonPath('messages.0.id', $message->id)
        ->assertJsonPath('messages.0.threadDraft', ['title' => 'Search the docs', 'description' => 'Use [redacted].', 'repo' => 'acme/app', 'kind' => 'fix', 'files' => []]);
});

test('Claude hears what is wrong with a thread, and nothing is kept', function (array $change): void {
    $message = askYak($this->person);

    expect(askToPrepare($this->person, [...PREPARED, ...$change])['is_error'])->toBeTrue()
        ->and($message->refresh()->thread_draft)->toBeNull();
})->with([
    'unknown repository' => [['repository' => 'acme/hidden']],
    'no title' => [['title' => '']],
    'a title that is no text' => [['title' => ['x']]],
    'a description that the form cannot hold' => [['description' => str_repeat('x', 4001)]],
    'an unknown kind' => [['kind' => 'deploy']],
]);

test('without a repository the person picks one', function (): void {
    $message = askYak($this->person);
    $answer = askToPrepare($this->person, array_diff_key(PREPARED, ['repository' => null]));

    expect($answer['content'])->toContain('picks its repository')->and($message->refresh()->thread_draft['repo'])->toBeNull();
});

test('a new session knows the thread that was prepared and not started', function (): void {
    askYak($this->person);
    askToPrepare($this->person, PREPARED);
    $first = askSessionOf($this->person);
    askClaudeSays($first, askClaudeAnswers('The thread is ready.'));
    app(AskSessions::class)->end($first->refresh());

    askYak($this->person, 'Make the title shorter');

    expect(askCommandsTo(askSessionOf($this->person), 'turn')[0]['text'])->toContain('did not start: Search the docs')->toContain('Use full-text search.');
});
