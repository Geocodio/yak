<?php

use App\Models\PendingSteeringMessage;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\FakeBrokerStreams;

require_once __DIR__ . '/../Support/LiveQuestionHelpers.php';

beforeEach(function () {
    app()->singleton(BrokerStreams::class, FakeBrokerStreams::class);
});

it('opens a running thread from the list on a phone, reads the overview, answers the question and sends a queued message now', function () {
    [$thread, , , $user] = threadWithRunningTurn();
    $thread->forceFill(['title' => 'Add team invites'])->save();
    questionLineFor($thread, [widthQuestion()]);
    $this->actingAs($user);

    $page = visit('/')->on()->mobile()
        ->click("[data-testid=\"app-content\"] [data-testid=\"thread-list-panel\"] a[href\$=\"/threads/{$thread->public_id}\"]")
        ->assertVisible('[data-testid="thread-phone-tabs"]')
        ->assertVisible('[data-testid="questions-form"]')
        ->assertNoJavaScriptErrors();

    $page->click('[data-testid="thread-phone-tab-overview"]')
        ->assertVisible('[data-testid="thread-sidebar"]')
        ->click('[data-testid="thread-phone-tab-chat"]')
        ->assertMissing('[data-testid="thread-sidebar"]:visible')
        ->click('[data-testid="question-q1"] [role="radio"] >> nth=1')
        ->click('[data-testid="questions-submit"]')
        ->assertMissing('[data-testid="questions-form"]');

    $command = collect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->firstWhere('type', 'answer_question');
    expect((array) $command['answers'])->toBe(['Which width?' => 'Laptop']);

    $page->fill('[data-testid="thread-composer-input"]', 'Also cover the empty state')
        ->click('[data-testid="thread-send"]');

    waitUntilPresent($page, '[data-testid^="queued-message-send-"]');
    $page->assertSeeIn('[data-testid="thread-queued-messages"]', 'Also cover the empty state')
        ->click('[data-testid^="queued-message-send-"]')
        ->assertMissing('[data-testid="thread-queued-messages"]');

    $page->assertSee('Sent. Yak reads it at its next step.')
        ->assertSeeIn('[data-testid="thread-conversation-scroller"]', 'Also cover the empty state')
        ->assertNoJavaScriptErrors();

    $queued = PendingSteeringMessage::query()->sole();
    expect($queued->text)->toContain('Also cover the empty state')
        ->and($queued->author_user_id)->toBe($user->id);
});
