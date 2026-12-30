<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\SlashCommands;
use App\Services\Threads\SteeringDelivery;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia;

require_once __DIR__ . '/../../Support/ThreadTurnHelpers.php';
require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * @return array<string, mixed>
 */
function threadRuntimeCommandsLine(): array
{
    return [
        'type' => 'runner',
        'event' => 'commands',
        'commands' => [
            ['name' => 'greet', 'description' => 'Say hello', 'argumentHint' => '<who>', 'builtin' => false],
            ['name' => 'review-notes', 'description' => 'Review notes', 'argumentHint' => null, 'builtin' => false],
            ['name' => 'compact', 'description' => 'Compact the context', 'argumentHint' => '', 'builtin' => true],
            ['name' => 'config', 'description' => 'Open settings', 'argumentHint' => null, 'builtin' => true],
            ['name' => 'doctor', 'description' => 'Diagnose', 'argumentHint' => null, 'builtin' => true],
            ['name' => 'clear', 'description' => 'Claude clear', 'argumentHint' => null, 'builtin' => true],
        ],
        'skills' => ['greet'],
        'terminal' => ['doctor'],
    ];
}

it('stores the usable commands and offers them after the Yak commands, also to a new thread of the repository', function (): void {
    $repository = Repository::factory()->create();
    $thread = Thread::factory()->create(['repo' => $repository->slug]);
    $commands = app(SlashCommands::class);
    expect(array_column($commands->forThread($thread)['commands'], 'name'))->toBe(['clear']);

    $commands->capture($thread, threadRuntimeCommandsLine());

    $expected = [
        ['name' => 'greet', 'description' => 'Say hello', 'argumentHint' => '<who>', 'kind' => 'skill'],
        ['name' => 'review-notes', 'description' => 'Review notes', 'argumentHint' => null, 'kind' => 'command'],
        ['name' => 'compact', 'description' => 'Compact the context', 'argumentHint' => null, 'kind' => 'command'],
        ['name' => 'clear', 'description' => 'Claude clear', 'argumentHint' => null, 'kind' => 'command'],
    ];
    expect($thread->fresh()->slash_commands)->toBe($expected)
        ->and($thread->fresh()->slash_commands_captured_at)->not->toBeNull()
        ->and($repository->fresh()->slash_commands)->toBe($expected)
        ->and($repository->fresh()->slash_commands_captured_at)->not->toBeNull();

    $offered = $commands->forThread($thread->fresh());
    expect(array_column($offered['commands'], 'name'))->toBe(['clear', 'greet', 'review-notes', 'compact'])
        ->and($offered['commands'][0]['kind'])->toBe('yak')
        ->and($offered['capturedAt'])->not->toBeNull();

    $fresh = Thread::factory()->create(['repo' => $repository->slug]);
    expect($fresh->slash_commands)->toBeNull()
        ->and(array_column($commands->forThread($fresh)['commands'], 'name'))->toBe(['clear', 'greet', 'review-notes', 'compact']);

    foreach (['/greet' => true, '/greet hello' => true, '/unknown thing' => false, 'please /greet' => false, '/gree' => false] as $text => $isKnown) {
        expect($commands->startsWithKnownCommand($thread->fresh(), $text))->toBe($isKnown, $text);
    }

    $this->withoutVite();
    $paused = Thread::factory()->paused()->create(['repo' => $repository->slug]);
    $this->actingAs(User::factory()->create())->get("/threads/{$paused->public_id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('slashCommands.commands.0.name', 'clear')
            ->where('slashCommands.commands.1.name', 'greet')
            ->has('slashCommands.capturedAt'));
});

it('captures the list from a runner line and queues a command sent during a running turn', function (): void {
    [$thread] = runningTurnFor();
    app(BrokerStreams::class)->register('threads:' . $thread->id);
    app(BrokerStreams::class)->pushOut('threads:' . $thread->id, 1, 1, threadRuntimeCommandsLine());

    Artisan::call('yak:thread-drivers', ['--once' => true]);

    expect(array_column($thread->fresh()->slash_commands, 'name'))->toBe(['greet', 'review-notes', 'compact', 'clear']);

    YakTask::factory()->create(['thread_id' => $thread->id]);
    $thread->forceFill(['runner_model' => 'sonnet', 'model' => 'sonnet'])->save();
    $this->mock(SteeringDelivery::class)->shouldNotReceive('deliver');

    $result = app(ThreadMessageSender::class)->send($thread->fresh(), User::factory()->create(), new ThreadMessageInput('/greet hello world', null, null, null, MessageDelivery::Steer, null));

    expect($result->status)->toBe('queued')
        ->and(PendingSteeringMessage::where('text', '/greet hello world')->sole()->mode->value)->toBe('queue');
});
