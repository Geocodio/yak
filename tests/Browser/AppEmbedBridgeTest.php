<?php

use App\Models\Thread;
use App\Models\YakTask;

/** Stands in for the app's script message handler; every message the page posts lands in `window.__sent`. */
function stubAppHandler(mixed $page): void
{
    $page->script('window.__sent = []; window.webkit = { messageHandlers: { yak: { postMessage: (message) => window.__sent.push(message) } } }; true');
}

/** The messages of this type the stubbed handler got, as JSON. */
function sentOfType(mixed $page, string $type, string $result = 'JSON.stringify(sent)'): mixed
{
    return settled($page, "window.__sent.some((message) => message.type === '{$type}')", "(() => { const sent = window.__sent.filter((message) => message.type === '{$type}'); return {$result}; })()");
}

it('switches thread on open without a full page load and follows focus', function () {
    [$user, , $headers] = embedPhone();
    $first = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'title' => 'First thread']);
    $second = Thread::factory()->create(['created_by_user_id' => $user->id, 'owner_user_id' => $user->id, 'title' => 'Second thread']);
    YakTask::factory()->withClarificationQuestions([
        ['id' => 'scope', 'header' => 'Scope', 'question' => 'Which scope?', 'options' => [['label' => 'Small', 'description' => 'Only the import job'], ['label' => 'Large', 'description' => 'Every job']], 'multi_select' => false],
    ])->create(['thread_id' => $second->id, 'started_by_user_id' => $user->id]);

    $page = visitEmbedThread($first, $headers);
    stubAppHandler($page);
    $page->script("window.__sameDocument = true; window.__yakEmbed.receive({ v: 1, type: 'open', threadId: '{$second->public_id}', fragment: 'card-question' }); true");
    waitUntilPresent($page, '[data-testid="questions-form"]');

    expect(settled($page, "location.pathname.endsWith('{$second->public_id}')", 'window.__sameDocument === true && location.hash'))->toBe('#card-question')
        ->and(settled($page, "document.getElementById('card-question')?.hasAttribute('data-fragment-target')", 'true'))->toBeTrue()
        ->and(sentOfType($page, 'threadChanged', 'sent[0].previousThreadId'))->toBe($first->public_id);
    $page->assertNoJavaScriptErrors();
});
