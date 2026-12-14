<?php

use App\Enums\RunnerState;
use App\Models\Connection;
use App\Models\ThreadAgent;
use App\Services\Connections\ThreadConnections;
use App\Services\Threads\ThreadTurns;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    $this->connection = Connection::factory()->create(['slug' => 'chat', 'allowed_tools' => ['read_messages'], 'tools' => [
        ['name' => 'read_messages', 'description' => 'Reads.', 'inputSchema' => ['type' => 'object']],
        ['name' => 'send_message', 'description' => 'Sends.', 'inputSchema' => ['type' => 'object']],
    ]]);
    [$this->thread, $this->task] = threadWithTask();
    $this->thread->forceFill([
        'runner_state' => RunnerState::Idle,
        'runner_model' => 'sonnet',
        'runner_pushable_repositories' => [],
        'runner_connections_fingerprint' => app(ThreadConnections::class)->fingerprint($this->thread),
    ])->save();

    $this->sent = new ArrayObject;
    $commands = fakeTurnCollaborators()['commands'];

    foreach (['kill', 'startRunner', 'turn'] as $command) {
        $commands->shouldReceive($command)->andReturnUsing(function () use ($command): void {
            $this->sent[] = $command;
        });
    }
});

it('restarts the live runner when the connection tools changed', function (array $change) {
    $this->connection->update($change);

    app(ThreadTurns::class)->start($this->task, 'next', null, null);

    expect($this->sent->getArrayCopy())->toBe(['kill', 'startRunner', 'turn']);
})->with([
    'a tool was allowed' => [['allowed_tools' => ['read_messages', 'send_message']]],
    'the connection was turned off' => [['is_active' => false]],
]);

it('keeps the live runner when the same tools are offered', function () {
    $this->connection->update(['allowed_tools' => ['read_*'], 'description' => 'Other words.']);

    app(ThreadTurns::class)->start($this->task, 'next', null, null);

    expect($this->sent->getArrayCopy())->toBe(['turn']);
});

it('keeps the live runner while its background agents work', function () {
    $this->connection->update(['allowed_tools' => null]);
    ThreadAgent::factory()->create(['thread_id' => $this->thread->id]);

    app(ThreadTurns::class)->start($this->task, 'next', null, null);

    expect($this->sent->getArrayCopy())->toBe(['turn']);
});

it('keeps a live runner that has no fingerprint', function () {
    $this->thread->forceFill(['runner_connections_fingerprint' => null])->save();
    $this->connection->update(['allowed_tools' => null]);

    app(ThreadTurns::class)->start($this->task, 'next', null, null);

    expect($this->sent->getArrayCopy())->toBe(['turn']);
});
