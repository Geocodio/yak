<?php

use App\Enums\AutomationRunState;
use App\Enums\ConnectionAccess;
use App\Http\Resources\AutomationRowData;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->person = User::factory()->create();
});

it('renders the page with the props the front end reads', function () {
    Automation::factory()->active()->time()->create(['name' => 'Weekly report', 'created_by_user_id' => $this->person->id]);

    $this->actingAs($this->person)->get(route('automations.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Automations/Index')
            ->has('automations', 1, fn (Assert $row) => $row->where('name', 'Weekly report')->where('canEdit', true)->has('runs')->etc())
            ->has('picker.accounts')
            ->has('connections')
            ->has('people')
            ->where('sentryUrl', route('channels'))
            ->where('callUrl', null));
});

it('lists the tools that change things on the card so a person can allow them by name', function () {
    $connection = Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics', 'is_active' => true, 'tools' => [
        ['name' => 'read_report', 'annotations' => ['readOnlyHint' => true]],
        ['name' => 'archive_report'],
    ]]);
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id]);
    Automation::factory()->create(['thread_id' => $thread->id, 'is_draft' => true, 'created_by_user_id' => $this->person->id, 'allowed_writes' => []]);

    $card = ThreadAutomationData::for($thread, $this->person);

    expect($card['trigger'])->toBe('time')
        ->and($card['writeTools'])->toBe([['name' => 'analytics.archive_report', 'label' => 'Archive report in Analytics', 'isAllowed' => false]])
        ->and($connection->exists)->toBeTrue();
});

it('says in words when an automation starts', function (array $attributes, string $text) {
    $analytics = Connection::factory()->create(['name' => 'Analytics']);
    if (isset($attributes['check'])) {
        $attributes['check'] += ['connectionId' => $analytics->id, 'tool' => 'read_report', 'path' => 'total'];
    }

    expect(AutomationRowData::triggerText(Automation::factory()->make($attributes)))->toBe($text);
})->with([
    'on the hour' => [['trigger' => 'time', 'schedule' => ['every' => 'hour', 'at' => '09:00']], 'Every hour'],
    'past the hour' => [['trigger' => 'time', 'schedule' => ['every' => 'hour', 'at' => '09:05']], 'Every hour, 5 minutes past'],
    'a check each hour' => [['trigger' => 'check', 'check' => ['everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100]]], 'Every hour, checks if a number from Analytics is above 100'],
    'a check each half hour' => [['trigger' => 'check', 'check' => ['everyMinutes' => 30, 'rule' => ['kind' => 'below', 'value' => 5]]], 'Every 30 minutes, checks if a number from Analytics is below 5'],
    'a check twice a day' => [['trigger' => 'check', 'check' => ['everyMinutes' => 720, 'rule' => ['kind' => 'change', 'value' => 20]]], 'Every 12 hours, checks if a number from Analytics moves by more than 20%'],
]);

it('shows the numbers of a check only to a person who may use the connection', function () {
    $connection = Connection::factory()->create(['access' => ConnectionAccess::Chosen]);
    $connection->users()->attach($this->person->id);
    $automation = Automation::factory()->active()->check()->create(['created_by_user_id' => $this->person->id]);
    $automation->update(['check' => [...$automation->check, 'connectionId' => $connection->id]]);
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Quiet, ...$automation->readingColumns(80)]);
    AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => AutomationRunState::Result, ...$automation->readingColumns(132)]);

    $readings = AutomationRowData::for($automation, $this->person)['readings'];

    expect(array_column($readings, 'value'))->toBe([80.0, 132.0])
        ->and(array_column($readings, 'isFound'))->toBe([false, true])
        ->and(AutomationRowData::for($automation, User::factory()->create())['readings'])->toBe([]);
});
