<?php

use App\Enums\ConnectionAccess;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ThreadConnections;

it('lists the connections people in the thread may use, with tools and without a token or an address', function () {
    $thread = Thread::factory()->create();
    $open = Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics', 'allowed_tools' => ['read_*'], 'tools' => [
        ['name' => 'read_report', 'description' => 'Reads a report.', 'inputSchema' => ['type' => 'object']],
        ['name' => 'delete_report', 'description' => 'Deletes.', 'inputSchema' => ['type' => 'object']],
    ]]);
    Connection::factory()->create(['is_active' => false]);
    Connection::factory()->create(['access' => ConnectionAccess::Chosen]);
    Connection::factory()->create(['tools' => []]);

    $line = app(ThreadConnections::class)->startLine($thread);

    expect($line)->toHaveCount(1)
        ->and($line[0]['slug'])->toBe('analytics')
        ->and(array_column($line[0]['tools'], 'name'))->toBe(['read_report'])
        ->and(json_encode($line))->not->toContain($open->url)->not->toContain('token');
});

it('offers a chosen connection when one of the people who can see the thread may use it', function () {
    $person = User::factory()->create();
    $thread = Thread::factory()->create();
    $chosen = Connection::factory()->create(['access' => ConnectionAccess::Chosen]);
    $chosen->users()->attach($person->id);

    expect(app(ThreadConnections::class)->startLine($thread))->toHaveCount(1);

    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();

    expect(app(ThreadConnections::class)->startLine($thread->fresh()))->toBe([]);
});

it('keeps the empty objects of a tool schema, so the agent does not refuse the whole server', function () {
    $inputSchema = '{"type":"object","properties":{"anchor":{"type":"object","additionalProperties":{}},"required":{"type":"array","items":{},"default":[]}},"required":[],"additionalProperties":false}';
    Connection::factory()->create(['tools' => [
        ['name' => 'whoami', 'description' => '', 'inputSchema' => json_decode('{"type":"object","properties":{}}', true)],
        ['name' => 'save_comment', 'description' => '', 'inputSchema' => json_decode($inputSchema, true)],
    ]]);

    $tools = app(ThreadConnections::class)->startLine(Thread::factory()->create())[0]['tools'];

    expect(json_encode($tools[0]['inputSchema']))->toBe('{"type":"object","properties":{}}')
        ->and(json_encode($tools[1]['inputSchema']))->toBe($inputSchema);
});
