<?php

use App\Channels\Slack\CoOwnerBlocks;
use App\Enums\CoOwnerRequestStatus;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;

function slackActionsText(array $blocks): string
{
    return (string) json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** @return list<string> */
function slackActionsButtonIds(array $blocks): array
{
    return collect($blocks)->where('type', 'actions')->flatMap(fn (array $block) => array_column($block['elements'], 'action_id'))->all();
}

it('words the held thread reply with the areas, the reason and who was asked, in the order asked', function (): void {
    $second = User::factory()->create(['name' => 'Sam Lee']);
    $first = User::factory()->create(['name' => 'Ada Ray']);
    $blocks = CoOwnerBlocks::threadHeld(heldRequest(['asked_user_ids' => [$second->id, $first->id]]));

    expect(slackActionsText($blocks))->toContain(
        'Your change is built and CI passed. It needs a co-owner before I open a PR.',
        'It touches API response pipeline (high risk). It shapes every response. Changes to areas like this get a second person with write access to acme/web, whoever asks for them.',
        "I've asked Sam Lee and Ada Ray. Anyone with write access to acme/web can pick it up, so feel free to share the thread link.",
        'CI passed on yak/fix-login',
        'Held since 14:05 · expires in 7 days',
        'https://github.com/acme/web/compare/main...yak/fix-login',
    )->and(slackActionsButtonIds($blocks))->toBe(['yak_link_view_changes', 'yak_link_open_task', 'yak_coowner_withdraw']);
});

it('explains why a change is held and whom it could ask', function (array $attributes, string $expected): void {
    expect(slackActionsText(CoOwnerBlocks::threadHeld(heldRequest($attributes))))->toContain($expected)->not->toContain('so I asked');
})->with([
    'several areas, with the reason of the riskiest' => [['matched_areas' => [
        ['name' => 'A', 'risk' => 'high', 'rationale' => 'r', 'paths' => []],
        ['name' => 'B', 'risk' => 'critical', 'rationale' => 'worse', 'paths' => []],
        ['name' => 'C', 'risk' => 'high', 'rationale' => 'r', 'paths' => []],
    ]], 'It touches A (high risk), B (critical risk) and C (high risk). worse'],
    'an area without a reason' => [['matched_areas' => [['name' => 'A', 'risk' => 'high', 'rationale' => '', 'paths' => []]]], 'It touches A (high risk). Changes to areas'],
    'config files of Yak' => [['hold_reasons' => ['floor'], 'matched_areas' => []], "It changes Yak's own config files, which always need a co-owner."],
    'files that could not be checked' => [['hold_reasons' => ['unchecked'], 'matched_areas' => []], 'Yak could not check every changed file against the risk profile, so it holds the change to be safe.'],
    'nobody to ask' => [['asked_user_ids' => []], 'Nobody could be asked yet: no tagged co-owner, earlier reviewer or fallback owner resolves to a linked user with write access. Anyone with write access to acme/web can approve from the thread.'],
    'a tagged person without write access' => [['asked_user_ids' => [], 'ask_attempts' => [['entry' => 'Tag <Er>', 'kind' => 'tagged', 'outcome' => 'no_write_access']]], 'Tag &lt;Er&gt;, who you tagged, has no write access to acme/web now. Nobody could be asked yet'],
]);

it('builds the direct message with the details and three buttons', function (): void {
    $request = heldRequest();
    $blocks = CoOwnerBlocks::directMessage($request, User::factory()->create());

    expect($blocks[0]['text']['text'])->toBe('Jane Doe needs a co-owner for a change')
        ->and(slackActionsText($blocks))->toContain(
            'Yak finished a task for Jane and CI passed. It touches an area the acme/web risk profile rates high, so a second person with write access takes a look before a PR opens. Would you co-own it?',
            '*Matched area*\nAPI response pipeline (high)\nIt shapes every response.',
            '`app/new.php` new',
            '+42 −3 across 2 files',
            '*CI*\nPassed',
            '<https://github.com/acme/web/compare/main...yak/fix-login|View changes on GitHub>',
            'Approve & open PR',
            'Request changes',
            'Reject',
            'Held since 14:05 · expires in 7 days · Approving makes you the responsible reviewer',
        )->not->toContain('`app/Http/Middleware/Authenticate.php` new')
        ->and(slackActionsButtonIds($blocks))->toBe(['yak_coowner_approve', 'yak_link_request_changes', 'yak_coowner_reject']);

    $buttons = $blocks[4]['elements'];

    expect($buttons[0])->toMatchArray(['style' => 'primary', 'value' => (string) $request->id])
        ->and($buttons[2])->toMatchArray(['style' => 'danger', 'value' => (string) $request->id])->toHaveKey('confirm')
        ->and($buttons[1]['url'])->toEndWith('/threads/' . $request->task->thread()->first()->public_id . '#card-co-owner');
});

it('words the direct message of a hold without areas without a risk level', function (string $reason, string $sentence): void {
    $blocks = CoOwnerBlocks::directMessage(heldRequest(['hold_reasons' => [$reason], 'matched_areas' => []]), User::factory()->create());

    expect($blocks[1]['text']['text'])->toBe("Yak finished a task for Jane and CI passed. {$sentence} Would you co-own it?")
        ->and(slackActionsText($blocks))->toContain('*Why it is held*', '`app/new.php`')->not->toContain('rates unknown')->not->toContain('Matched area');
})->with([
    ['floor', "It changes Yak's own config files, which always need a co-owner."],
    ['unchecked', 'Yak could not check every changed file against the risk profile, so it holds the change to be safe.'],
]);

it('keeps untrusted area names, reasons, paths and branch names inert', function (): void {
    $request = heldRequest(
        ['matched_areas' => [['name' => '<!channel> & co', 'risk' => 'high', 'rationale' => '<@U1> see <https://evil|click>', 'paths' => ['a/<b>.php']]]],
        ['branch_name' => 'yak/a<b>|c&d'],
    );

    $text = slackActionsText([...CoOwnerBlocks::threadHeld($request), ...CoOwnerBlocks::directMessage($request, User::factory()->create())]);

    expect($text)->toContain(
        '&lt;!channel&gt; &amp; co',
        '&lt;@U1&gt; see &lt;https://evil|click&gt;',
        'a/&lt;b&gt;.php',
        'CI passed on yak/a&lt;b&gt;|c&amp;d',
        'compare/main...yak/a%3Cb%3E%7Cc%26d',
    )->not->toContain('<!channel>')
        ->not->toContain('<@U1>')
        ->not->toContain('<https://evil')
        ->not->toContain('yak/a<b>');
});

it('stays within the Slack limits for a long reason and a long requester name', function (): void {
    $request = heldRequest(['matched_areas' => [['name' => 'A', 'risk' => 'high', 'rationale' => str_repeat('x', 5000), 'paths' => []]]], ['author_name' => str_repeat('A', 255)]);

    $blocks = CoOwnerBlocks::directMessage($request, User::factory()->create());

    expect(mb_strlen($blocks[2]['fields'][1]['text']))->toBeLessThan(2000)
        ->and(mb_strlen($blocks[0]['text']['text']))->toBeLessThanOrEqual(150)
        ->and($blocks[0]['text']['text'])->toEndWith(' needs a co-owner for a change');
});

it('names the person who started the main thread when a sub-thread has no starter', function (): void {
    $main = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $main->id, 'started_by_user_id' => User::factory()->create(['name' => 'Ada Ray'])->id]);
    $request = heldRequest([], ['author_name' => null, 'slack_user_id' => null, 'thread_id' => Thread::factory()->create(['parent_thread_id' => $main->id, 'root_thread_id' => $main->id])->id]);
    $request->task->update(['started_by_user_id' => null]);

    expect(slackActionsText(CoOwnerBlocks::directMessage($request->fresh(), User::factory()->create())))->toContain('for Ada and');
});

it('builds the reminder and the thread note for it', function (): void {
    $request = heldRequest();
    $blocks = CoOwnerBlocks::reminder($request);

    expect(slackActionsText($blocks))->toContain(
        "Still waiting: Jane's change to acme/web has been held for 2 days.",
        'API response pipeline ● High  ·  Requested by Jane Doe  ·  ✓ CI passed  ·  +42 −3',
        'Expires in 5 days',
    )->and(slackActionsButtonIds($blocks))->toBe(['yak_coowner_approve', 'yak_link_request_changes', 'yak_coowner_reject'])
        ->and(CoOwnerBlocks::reminderNoteText($request))->toBe('Still waiting for a co-owner. Nobody could be asked yet, so anyone with write access to acme/web can approve from the thread. The request expires in 5 days.');

    $request->update(['asked_user_ids' => [User::factory()->create(['name' => 'Sam Lee'])->id]]);

    expect(CoOwnerBlocks::reminderNoteText($request->refresh()))->toBe('Still waiting for a co-owner. I asked Sam Lee again. The request expires in 5 days.');
});

it('words the resolved direct message for each outcome, with no buttons', function (): void {
    $decider = User::factory()->create(['name' => 'Sam Lee']);
    $request = heldRequest(['decided_by_user_id' => $decider->id, 'decided_at' => now()->setTime(15, 30)]);

    foreach ([
        [CoOwnerRequestStatus::Rejected, 'Rejected by Sam Lee at 3:30 PM. The branch was deleted and no PR was opened.'],
        [CoOwnerRequestStatus::Withdrawn, 'Withdrawn by Sam Lee at 3:30 PM. No action needed. The branch was deleted and no PR was opened.'],
        [CoOwnerRequestStatus::ChangesRequested, 'Sam Lee requested changes at 3:30 PM. Yak is running a follow-up and will ask again.'],
        [CoOwnerRequestStatus::Expired, 'Expired. Nobody decided within 7 days, so the task was closed and no PR was opened. If you still want it, Jane can ask Yak again in the thread.'],
        [CoOwnerRequestStatus::Superseded, 'Replaced by a newer run of this task. No action needed.'],
    ] as [$status, $expected]) {
        $blocks = CoOwnerBlocks::resolved($request->forceFill(['status' => $status]), $decider);

        expect($blocks[0]['text']['text'])->toBe($expected)->and(slackActionsButtonIds($blocks))->toBe([]);
    }

    $request->forceFill(['decided_by_user_id' => null])->unsetRelation('decidedBy');

    expect(CoOwnerBlocks::resolved($request->forceFill(['status' => CoOwnerRequestStatus::Withdrawn]), $decider)[0]['text']['text'])
        ->toBe('Withdrawn at 3:30 PM. No action needed. The branch was deleted and no PR was opened.')
        ->and(CoOwnerBlocks::resolved($request->forceFill(['status' => CoOwnerRequestStatus::Rejected]), $decider)[0]['text']['text'])
        ->toStartWith('Rejected by A co-owner at 3:30 PM');
});

it('words the approved direct message for the approver and for others, with a PR button only when there is a PR', function (): void {
    $approver = User::factory()->create(['name' => 'Sam Lee']);
    $request = heldRequest(
        ['status' => CoOwnerRequestStatus::Approved, 'decided_by_user_id' => $approver->id, 'decided_at' => now()->setTime(15, 30)],
        ['pr_url' => 'https://github.com/acme/web/pull/42', 'pr_number' => 42],
    );

    $forApprover = CoOwnerBlocks::resolved($request, $approver);

    expect($forApprover[0]['text']['text'])->toBe("Approved by Sam Lee. PR #42 opened, you're the responsible reviewer.")
        ->and(CoOwnerBlocks::resolved($request, User::factory()->create())[0]['text']['text'])->toBe('Approved by Sam Lee. PR #42 is open.')
        ->and($forApprover[1]['elements'][0])->toMatchArray(['action_id' => 'yak_link_view_pr', 'url' => 'https://github.com/acme/web/pull/42'])
        ->and($forApprover[1]['elements'][0]['text']['text'])->toBe('View PR #42')
        ->and($forApprover[2]['elements'][0]['text'])->toBe('Approved 3:30 PM · Jane has been told in the original thread');

    $request->task->pr_url = null;

    expect(slackActionsButtonIds(CoOwnerBlocks::resolved($request, $approver)))->toBe([]);
});

it('words the thread notes, and offers a new run after an expired request', function (): void {
    $decider = User::factory()->create(['name' => 'Sam Lee']);
    $request = heldRequest(['decided_by_user_id' => $decider->id]);
    $note = fn (CoOwnerRequestStatus $status): array => CoOwnerBlocks::threadResolved($request->forceFill(['status' => $status]));

    expect($note(CoOwnerRequestStatus::Rejected)[0]['text']['text'])->toBe('Sam Lee rejected this change, so no PR was opened. The branch was deleted.')
        ->and($note(CoOwnerRequestStatus::ChangesRequested)[0]['text']['text'])->toBe("Sam Lee asked for changes. I'm working on them and will ask again.")
        ->and($note(CoOwnerRequestStatus::Approved))->toBe([]);

    $blocks = $note(CoOwnerRequestStatus::Expired);

    expect($blocks[0]['text']['text'])->toBe('This request expired after 7 days without a co-owner. The task is closed. Nobody approved or rejected it, so no PR was opened. The branch yak/fix-login is kept for now.')
        ->and($blocks[1]['text']['text'])->toBe('To pick it up again, ask me in this thread, for example @Yak try this again, and I will start a new run and hold it for a co-owner.')
        ->and(slackActionsButtonIds($blocks))->toBe(['yak_link_open_task']);
});
