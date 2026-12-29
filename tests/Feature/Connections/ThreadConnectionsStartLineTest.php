<?php

use App\Enums\ConnectionAccess;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ThreadConnections;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
});

it('lists the active connections with their allowed tools, without a token or an address, and keeps empty objects', function () {
    $schema = '{"type":"object","properties":{}}';
    $open = Connection::factory()->create(['slug' => 'analytics', 'allowed_tools' => ['read_*'], 'tools' => [
        ['name' => 'read_report', 'description' => 'Reads a report.', 'inputSchema' => json_decode($schema, true)],
        ['name' => 'delete_report', 'description' => 'Deletes.', 'inputSchema' => ['type' => 'object']],
    ]]);
    Connection::factory()->create(['is_active' => false]);
    Connection::factory()->create(['access' => ConnectionAccess::Chosen]);
    Connection::factory()->create(['tools' => []]);

    $line = app(ThreadConnections::class)->startLine(Thread::factory()->create());

    expect(array_column($line, 'slug'))->toBe(['analytics'])
        ->and(array_column($line[0]['tools'], 'name'))->toBe(['read_report'])
        ->and(json_encode($line[0]['tools'][0]['inputSchema']))->toBe($schema)
        ->and(json_encode($line))->not->toContain($open->url)->not->toContain('token');
});

it('offers a chosen connection only when one of the people who can see the thread may use it', function () {
    $person = User::factory()->create();
    $thread = Thread::factory()->create();
    Connection::factory()->create(['access' => ConnectionAccess::Chosen])->users()->attach($person->id);

    expect(app(ThreadConnections::class)->startLine($thread))->toHaveCount(1);

    $thread->forceFill(['visibility' => 'private', 'owner_user_id' => User::factory()->create()->id])->save();

    expect(app(ThreadConnections::class)->startLine($thread->fresh()))->toBe([]);
});
