<?php

use App\Models\Thread;

it('opens a thread only to its own token, from the ingress', function () {
    [$thread, $other] = Thread::factory()->count(2)->create();
    $hidden = Thread::factory()->create(['visibility' => 'private']);
    $url = fn (int $id) => "/internal/session-store/{$id}/length?session_id=a0a0a0a0-0000-4000-8000-000000000001&rel_path=a0a0a0a0-0000-4000-8000-000000000001.jsonl";

    $this->getJson($url($thread->id))->assertUnauthorized();
    $this->withToken('wrong')->getJson($url($thread->id))->assertUnauthorized();
    $this->withToken($other->sessionStoreToken())->getJson($url($thread->id))->assertUnauthorized();
    $this->withToken($thread->sessionStoreToken())->getJson($url($thread->id))->assertOk();
    $this->withToken($thread->sessionStoreToken())->getJson($url(999999))->assertNotFound();
    $this->withToken($hidden->sessionStoreToken())->getJson($url($hidden->id))->assertOk();

    $this->withServerVariables(['REMOTE_ADDR' => '8.8.8.8'])
        ->withToken($thread->sessionStoreToken())->getJson($url($thread->id))->assertForbidden();
});
