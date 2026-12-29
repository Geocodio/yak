<?php

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\CreateThread;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Mcp\Request;

require_once __DIR__ . '/../Teleport/CliTestHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * @return array{0: bool, 1: string}
 */
function createThreadTool(array $arguments, User $person): array
{
    $response = app(CreateThread::class)->handle(new Request($arguments), new ToolCaller($person, null, ToolSource::Device));

    return [$response->isError(), (string) $response->content()];
}

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/widgets']);
    Repository::factory()->create(['slug' => 'acme/docs']);
    $this->person = User::factory()->create(['default_thread_visibility' => ThreadVisibility::Team]);
});

it('starts a thread from a local session and answers with its link', function () {
    [$device, $token] = makeDevice($this->person);
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $device->user_id]);

    $text = $this->postJson('/api/cli/v1/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'create_thread', 'arguments' => ['repo' => 'acme/widgets', 'description' => 'Fix the login bug']],
    ], cliHeaders($token) + ['Accept' => 'application/json, text/event-stream'])->assertOk()->json('result.content.0.text');

    $thread = Thread::query()->sole();

    expect($text)->toContain($thread->public_id, route('threads.show', $thread))
        ->and($thread->repo)->toBe('acme/widgets')
        ->and($thread->source)->toBe(ThreadSource::Cli)
        ->and($thread->tasks()->sole()->mode)->toBe(TaskMode::Fix);
});

it('takes the options of the new-thread form and counts the first turn as asked by the person', function () {
    $account = ClaudeAccount::factory()->create(['validated_at' => now(), 'owner_user_id' => $this->person->id, 'name' => 'Work Max']);

    [$isError, $text] = createThreadTool([
        'repo' => 'acme/widgets', 'description' => 'Look into the slow export', 'mode' => 'research',
        'visibility' => 'private', 'claude_account' => 'work max', 'model' => 'haiku', 'effort' => 'high',
        'repositories' => [['repo' => 'acme/docs', 'role' => 'context']],
    ], $this->person);

    $thread = Thread::query()->sole();
    $task = $thread->tasks()->sole();

    expect($isError)->toBeFalse($text)
        ->and($thread->claude_account_id)->toBe($account->id)
        ->and($thread->model)->toBe('haiku')
        ->and($thread->effort)->toBe('high')
        ->and($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and($task->mode)->toBe(TaskMode::Research)
        ->and($thread->repositories()->pluck('repo')->all())->toContain('acme/docs');

    fakeTurnCollaborators()['commands']->shouldIgnoreMissing();
    fakeSettingsBaselineGitHub();
    Http::fake(['api.github.com/repos/*/git/trees/*' => Http::response(['tree' => []])]);
    app(ThreadTurns::class)->start($task, 'Look into the slow export', $this->person, null, speaker: TurnSpeaker::forTask($task));

    expect(TurnOrigin::for($thread)->isPerson())->toBeTrue()
        ->and(TurnOrigin::for($thread)->authorIds())->toBe([$this->person->id]);
});

it('refuses without an account, and names only the repositories and accounts that the person may pick', function () {
    [$isError, $text] = createThreadTool(['repo' => 'acme/widgets', 'description' => 'Fix it'], $this->person);
    expect($isError)->toBeTrue()->and($text)->toContain('No usable Claude account');

    ClaudeAccount::factory()->create(['validated_at' => now(), 'owner_user_id' => $this->person->id, 'name' => 'Work Max']);
    ClaudeAccount::factory()->create(['validated_at' => now(), 'owner_user_id' => User::factory()->create()->id, 'name' => 'Someone Else']);

    [$isError, $text] = createThreadTool(['repo' => 'acme/nope', 'description' => 'Fix it'], $this->person);
    expect($isError)->toBeTrue()->and($text)->toContain('acme/docs', 'acme/widgets');

    [$isError, $text] = createThreadTool(['repo' => 'acme/widgets', 'description' => 'Fix it', 'claude_account' => 'Someone Else'], $this->person);
    expect($isError)->toBeTrue()->and($text)->toContain('Work Max')->not->toContain('Someone Else (');

    expect(Thread::query()->count())->toBe(0);
});
