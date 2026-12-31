<?php

use App\Enums\NotificationType as Type;
use App\Enums\TaskMode;
use App\Models\User;
use App\Models\YakTask;
use App\Services\DirectMessageRecipients;

/**
 * The names of who gets a direct message about a task, without saving the task.
 *
 * @param  array<string, mixed>  $attributes
 */
function reviewsG5Recipients(Type $type, array $attributes, ?User $starter, ?User $responsible): string
{
    $task = (new YakTask)->forceFill($attributes + ['id' => 1, 'mode' => TaskMode::Fix])
        ->setRelation('startedBy', $starter)
        ->setRelation('responsibleUser', $responsible);

    return implode(',', array_map(fn (User $user): string => $user->name, app(DirectMessageRecipients::class)->for($task, $type)));
}

function reviewsG5Person(string $name, int $id, bool $wantsMessages = true): User
{
    return (new User)->forceFill(['id' => $id, 'name' => $name, 'direct_messages_enabled' => $wantsMessages]);
}

it('sends direct messages by source and event', function (): void {
    $starter = reviewsG5Person('Starter', 1);
    $owner = reviewsG5Person('Owner', 2);
    $pr = ['pr_url' => 'https://github.com/o/r/pull/1'];
    $rows = [
        ['slack', Type::Result, $pr, ''],
        ['slack', Type::Clarification, [], ''],
        ['github', Type::Error, [], ''],
        ['cli', Type::Result, $pr, ''],
        ['system', Type::Error, [], ''],
        ['email', Type::Clarification, [], 'Starter'],
        ['email', Type::Error, [], 'Starter'],
        ['email', Type::Result, $pr, 'Starter'],
        ['linear', Type::Clarification, [], 'Starter'],
        ['linear', Type::HeldStep, [], 'Starter'],
        ['linear', Type::Reminder, [], 'Starter'],
        ['linear', Type::Result, [], 'Starter'],
        ['linear', Type::Result, $pr, 'Starter,Owner'],
        ['linear', Type::Error, $pr, 'Starter'],
        ['linear', Type::Cancelled, [], 'Starter'],
        ['linear', Type::Progress, [], ''],
        ['linear', Type::Expiry, [], ''],
        ['dashboard', Type::Clarification, [], 'Starter'],
        ['dashboard', Type::Result, $pr, 'Starter,Owner'],
        ['dashboard', Type::Error, [], 'Starter'],
        ['dashboard', Type::Result, ['mode' => TaskMode::Setup] + $pr, 'Starter'],
        ['dashboard', Type::Result, ['parent_task_id' => 9] + $pr, 'Starter'],
        ['dashboard', Type::Error, ['parent_task_id' => 9], 'Starter'],
        ['dashboard', Type::Acknowledgment, [], ''],
        ['dashboard', Type::Retry, [], ''],
        ['sentry', Type::Result, $pr, 'Owner'],
        ['sentry', Type::Result, [], ''],
        ['sentry', Type::Error, [], ''],
        ['flaky-test', Type::Result, $pr, 'Owner'],
        ['flaky-test', Type::Error, [], ''],
        ['ci-failure', Type::Error, [], 'Owner'],
        ['ci-failure', Type::Result, [], 'Owner'],
        ['ci-failure', Type::Result, $pr, 'Owner'],
        ['ci-failure', Type::Cancelled, [], ''],
    ];
    $isAutomated = fn (string $source): bool => in_array($source, ['sentry', 'flaky-test', 'ci-failure'], true);
    $label = fn (array $row, string $names): string => "{$row[0]} {$row[1]->value} " . implode(' ', array_keys($row[2])) . " => {$names}";

    expect(array_map(fn (array $row): string => $label($row, reviewsG5Recipients($row[1], ['source' => $row[0]] + $row[2], $isAutomated($row[0]) ? null : $starter, $owner)), $rows))
        ->toBe(array_map(fn (array $row): string => $label($row, $row[3]), $rows));
});

it('sends one message to a person in two roles, none to one who turned them off, and none without people', function (): void {
    $task = ['source' => 'linear', 'pr_url' => 'https://github.com/o/r/pull/1'];
    $person = reviewsG5Person('Person', 1);
    $off = reviewsG5Person('Off', 2, wantsMessages: false);

    expect(reviewsG5Recipients(Type::Result, $task, $person, reviewsG5Person('Person', 1)))->toBe('Person')
        ->and(reviewsG5Recipients(Type::Result, $task, $off, $person))->toBe('Person')
        ->and(reviewsG5Recipients(Type::Result, $task, $person, $off))->toBe('Person')
        ->and(reviewsG5Recipients(Type::Result, $task, null, null))->toBe('');
});

it('sends the tuning digest to the admins who take direct messages, and to nobody else', function (): void {
    User::factory()->create(['name' => 'Admin', 'is_admin' => true]);
    User::factory()->create(['name' => 'Quiet admin', 'is_admin' => true, 'direct_messages_enabled' => false]);
    $member = User::factory()->create(['name' => 'Member', 'is_admin' => false]);

    expect(reviewsG5Recipients(Type::TuningSuggestions, ['source' => 'tune-pr-reviews'], $member, $member))->toBe('Admin')
        ->and(reviewsG5Recipients(Type::TuningSuggestions, ['source' => 'dashboard'], $member, $member))->toBe('');
});
