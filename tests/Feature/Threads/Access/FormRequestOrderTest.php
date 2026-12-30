<?php

use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;

it('checks who may see the thread before it validates the input', function (string $method, string $routeName, array $payload): void {
    config(['app.debug' => false]);
    $thread = Thread::factory()->private($owner = User::factory()->create())->create();
    $recipient = User::factory()->create();
    $stranger = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $recipient->id]);

    $missing = $this->actingAs($stranger)->json($method, route($routeName, ['thread' => 'zzzzzzzz']), $payload);
    $hidden = $this->actingAs($stranger)->json($method, route($routeName, $thread), $payload);

    expect($hidden->status())->toBe(404)
        ->and($missing->status())->toBe(404)
        ->and(str_replace($thread->public_id, 'ID', (string) $hidden->getContent()))
        ->toBe(str_replace('zzzzzzzz', 'ID', (string) $missing->getContent()));

    $this->actingAs($recipient)->json($method, route($routeName, $thread), $payload)->assertStatus(422);
    $this->actingAs($owner)->json($method, route($routeName, $thread), $payload)->assertStatus(422);
})->with([
    'reorder merge order' => ['put', 'threads.pull-requests.order', ['order' => 'nope']],
    'send message' => ['post', 'threads.messages.store', ['message' => '']],
    'store stack child' => ['post', 'threads.stack.children.store', ['name' => '']],
    'update stack limit' => ['patch', 'threads.stack.limit', ['limit' => 'nope']],
    'open pull request' => ['post', 'threads.pull-request.store', ['acknowledged_private_publish' => 'nope']],
    'link linear issue' => ['post', 'threads.linear-issues.store', ['issue' => '']],
    'teleport request' => ['post', 'threads.teleport-request.store', ['acknowledged_private_publish' => 'nope']],
]);

it('refuses a share update from a recipient and hides the thread from a stranger before it validates', function (): void {
    $payload = ['mode' => 'nope'];
    $thread = Thread::factory()->private($owner = User::factory()->create())->create();
    $recipient = User::factory()->create();
    $stranger = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $thread->id, 'user_id' => $recipient->id]);

    $this->actingAs($recipient)->putJson(route('threads.share.update', $thread), $payload)->assertForbidden();
    $this->actingAs($stranger)->putJson(route('threads.share.update', $thread), $payload)->assertNotFound();
    $this->actingAs($owner)->putJson(route('threads.share.update', $thread), $payload)->assertStatus(422);
});
