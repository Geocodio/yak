<?php

use App\Channels\Slack\BlockFormatter;
use App\Enums\NotificationType;
use App\Models\YakTask;

it('builds a header, context chips on milestones and an Open thread button that is primary for good news', function (): void {
    $task = YakTask::factory()->create(['repo' => 'acme/web', 'slack_channel' => 'C123']);
    $url = 'https://yak.example.com/tasks/' . $task->public_id;
    $chipTypes = [NotificationType::Acknowledgment, NotificationType::Result, NotificationType::Error, NotificationType::Expiry];
    $hintTypes = [NotificationType::Result, NotificationType::Clarification];

    foreach (NotificationType::cases() as $type) {
        $blocks = BlockFormatter::blocks($task, $type, 'Chewing through this now!', $url);
        $contexts = json_encode(collect($blocks)->where('type', 'context')->values());
        $button = collect($blocks)->firstWhere('type', 'actions')['elements'][0];

        expect($blocks[0])->toMatchArray(['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => 'Chewing through this now!']])
            ->and(str_contains($contexts, '*Task:* #' . $task->id))->toBe(in_array($type, $chipTypes, true), $type->value)
            ->and(str_contains($contexts, 'Mention @Yak if I miss something'))->toBe(in_array($type, $hintTypes, true), $type->value)
            ->and($button)->toMatchArray(['type' => 'button', 'action_id' => 'yak_view_task', 'url' => $url, 'text' => ['type' => 'plain_text', 'text' => 'Open thread']])
            ->and($button['style'] ?? null)->toBe(in_array($type, [NotificationType::Acknowledgment, NotificationType::Result], true) ? 'primary' : null, $type->value);
    }

    expect(BlockFormatter::blocks($task, NotificationType::Result, 'Done', $url)[1]['elements'][0]['text'])->toContain('*Repo:* `acme/web`', '*Mode:*');
});

it('leaves the mention hint out of a direct message and adds a View PR button once there is a PR', function (): void {
    $task = YakTask::factory()->create(['slack_channel' => 'D123', 'pr_url' => 'https://github.com/acme/web/pull/42']);

    foreach ([NotificationType::Result, NotificationType::Clarification] as $type) {
        expect(json_encode(BlockFormatter::blocks($task, $type, 'Done', null)))->not->toContain('Mention @Yak');
    }

    // Slack warns about a URL button without an action_id.
    expect(collect(BlockFormatter::blocks($task, NotificationType::Result, 'Done', 'https://yak.example.com/t'))->firstWhere('type', 'actions')['elements'])
        ->sequence(
            fn ($button) => $button->toMatchArray(['action_id' => 'yak_view_task']),
            fn ($button) => $button->toMatchArray(['action_id' => 'yak_view_pr', 'url' => 'https://github.com/acme/web/pull/42']),
        );
});

it('renders one button for each repository candidate, only on a question, with a cut label and the full value', function (): void {
    $long = str_repeat('x', 100);
    $task = YakTask::factory()->create(['repo' => 'unknown', 'session_id' => null, 'clarification_options' => ['acme/api', $long]]);
    $options = fn (NotificationType $type): ?array => collect(BlockFormatter::blocks($task, $type, 'Which?', null))->firstWhere('block_id', 'yak_clarify_options');

    $buttons = $options(NotificationType::Clarification)['elements'];

    expect($buttons)->toHaveCount(2)
        ->and($buttons[0])->toMatchArray(['type' => 'button', 'action_id' => 'yak_clarify_0', 'text' => ['type' => 'plain_text', 'text' => 'acme/api'], 'value' => $task->id . '|acme/api'])
        ->and(mb_strlen($buttons[1]['text']['text']))->toBeLessThanOrEqual(75)
        ->and($buttons[1]['value'])->toBe($task->id . '|' . $long)
        ->and($options(NotificationType::Progress))->toBeNull();

    $task->clarification_options = null;

    expect($options(NotificationType::Clarification))->toBeNull();
});

it('renders buttons for a single pending question and none for several', function (): void {
    $single = YakTask::factory()->withClarificationQuestions([sampleQuestion('scope', ['Small', 'Large'])->toArray()])->create();
    $several = YakTask::factory()->withClarificationQuestions()->create();
    $options = fn (YakTask $task): ?array => collect(BlockFormatter::blocks($task, NotificationType::Clarification, 'Which?', null))->firstWhere('block_id', 'yak_clarify_options');

    expect($options($single)['elements'])->toHaveCount(2)
        ->and(BlockFormatter::parseClarificationButtonValue($options($single)['elements'][1]['value']))->toBe(['taskId' => $single->id, 'questionId' => 'scope', 'label' => 'Large'])
        ->and($options($several))->toBeNull();
});
