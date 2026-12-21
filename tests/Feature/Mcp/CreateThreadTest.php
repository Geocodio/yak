<?php

use App\DataTransferObjects\TurnSpeaker;
use App\DataTransferObjects\YakToolCall;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Enums\ToolSource;
use App\Mcp\ToolCaller;
use App\Mcp\Tools\CreateThread;
use App\Mcp\YakToolCatalog;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnOrigin;
use App\Services\Threads\YakToolRouter;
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
    [$device, $token] = makeDevice();
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $device->user_id]);

    $text = test()->postJson('/api/cli/v1/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
        'params' => ['name' => 'create_thread', 'arguments' => ['repo' => 'acme/widgets', 'description' => 'Fix the login bug']],
    ], cliHeaders($token) + ['Accept' => 'application/json, text/event-stream'])->assertOk()->json('result.content.0.text');

    $thread = Thread::query()->sole();

    expect($text)->toContain($thread->public_id, route('threads.show', $thread))
        ->and($thread->repo)->toBe('acme/widgets')
        ->and($thread->source)->toBe(ThreadSource::Cli)
        ->and($thread->tasks()->sole()->mode)->toBe(TaskMode::Fix);
});

it('takes the options of the new-thread form', function () {
    $account = ClaudeAccount::factory()->create(['validated_at' => now(), 'owner_user_id' => $this->person->id, 'name' => 'Work Max']);

    [$isError, $text] = createThreadTool([
        'repo' => 'acme/widgets', 'description' => 'Look into the slow export', 'mode' => 'research',
        'visibility' => 'private', 'claude_account' => 'work max', 'model' => 'haiku', 'effort' => 'high',
        'repositories' => [['repo' => 'acme/docs', 'role' => 'context']],
    ], $this->person);

    $thread = Thread::query()->sole();

    expect($isError)->toBeFalse($text)
        ->and($thread->claude_account_id)->toBe($account->id)
        ->and($thread->model)->toBe('haiku')
        ->and($thread->effort)->toBe('high')
        ->and($thread->visibility)->toBe(ThreadVisibility::Private)
        ->and($thread->tasks()->sole()->mode)->toBe(TaskMode::Research)
        ->and($thread->repositories()->pluck('repo')->all())->toContain('acme/docs');
});

it('answers an unknown repo or account with the ones the person may pick', function () {
    ClaudeAccount::factory()->create(['validated_at' => now(), 'owner_user_id' => $this->person->id, 'name' => 'Work Max']);
    ClaudeAccount::factory()->create(['validated_at' => now(), 'owner_user_id' => User::factory()->create()->id, 'name' => 'Someone Else']);

    [$isError, $text] = createThreadTool(['repo' => 'acme/nope', 'description' => 'Fix it'], $this->person);
    expect($isError)->toBeTrue()->and($text)->toContain('acme/docs', 'acme/widgets');

    [$isError, $text] = createThreadTool(['repo' => 'acme/widgets', 'description' => 'Fix it', 'claude_account' => 'Someone Else'], $this->person);
    expect($isError)->toBeTrue()->and($text)->toContain('Work Max')->not->toContain('Someone Else (');

    expect(Thread::query()->count())->toBe(0);
});

it('refuses without a usable Claude account', function () {
    [$isError, $text] = createThreadTool(['repo' => 'acme/widgets', 'description' => 'Fix it'], $this->person);

    expect($isError)->toBeTrue()->and($text)->toContain('No usable Claude account');
});

it('is not offered inside a thread', function () {
    expect(YakToolCatalog::hiddenFor(Thread::factory()->create()))->toContain('create_thread');
});

it('counts the first turn as one the person asked for', function () {
    ClaudeAccount::factory()->default()->create(['validated_at' => now(), 'owner_user_id' => $this->person->id]);
    [$isError, $text] = createThreadTool(['repo' => 'acme/widgets', 'description' => 'Fix it'], $this->person);
    expect($isError)->toBeFalse($text);
    $thread = Thread::query()->sole();

    $task = $thread->tasks()->sole();
    fakeTurnCollaborators()['commands']->shouldIgnoreMissing();
    fakeSettingsBaselineGitHub();
    app(ThreadTurns::class)->start($task, 'Fix it', $this->person, null, speaker: TurnSpeaker::forTask($task));

    expect(TurnOrigin::for($thread)->isPerson())->toBeTrue()
        ->and(TurnOrigin::for($thread)->authorIds())->toBe([$this->person->id]);
});

it('does not run for the Claude of a thread, which would pass its own words off as the person\'s', function () {
    ClaudeAccount::factory()->create(['validated_at' => now(), 'owner_user_id' => $this->person->id]);
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id]);

    app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'create_thread', ['repo' => 'acme/widgets', 'description' => 'Fix it']));

    expect(Thread::query()->whereKeyNot($thread->id)->exists())->toBeFalse();
});
