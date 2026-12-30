<?php

use App\Enums\AutomationRunState;
use App\Http\Resources\AutomationRowData;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create(['name' => 'Jane Cooper']);
    $this->thread = fn (): Thread => Thread::factory()->create(['owner_user_id' => $this->person->id]);
});

it('shows the card and the row of an automation as far as the viewer may read it', function () {
    accessAreaScenarios([
        'renders the page with the props the front end reads' => function (): void {
            Automation::factory()->active()->time()->create(['name' => 'Weekly report', 'created_by_user_id' => $this->person->id]);

            $this->actingAs($this->person)->get(route('automations.index'))
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Automations/Index')
                    ->has('automations', 1, fn (Assert $row) => $row->where('name', 'Weekly report')->where('canEdit', true)->has('runs')->etc())
                    ->has('needsYou', 0)
                    ->has('settingUp', 0)
                    ->has('builtIns', 5)
                    ->where('callUrl', null));
        },
        'offers on the card the tools that change things, of the connections that work for the person' => function (): void {
            $tools = [['name' => 'read_report', 'annotations' => ['readOnlyHint' => true]], ['name' => 'archive_report'], ['name' => 'delete_report']];
            Connection::factory()->create(['name' => 'Analytics', 'slug' => 'analytics', 'is_active' => true, 'tools' => $tools]);
            Connection::factory()->create(['is_active' => false, 'tools' => $tools]);
            Connection::factory()->create(['access' => 'chosen', 'tools' => $tools]);
            $thread = ($this->thread)();
            $priya = User::factory()->create(['name' => 'Priya Shah']);
            $adam = User::factory()->create(['name' => 'Adam Berg']);
            $automation = Automation::factory()->create([
                'thread_id' => $thread->id, 'created_by_user_id' => $this->person->id, 'is_private' => false,
                'allowed_writes' => ['analytics.delete_report'], 'tell_user_ids' => [$this->person->id, $priya->id, $adam->id],
            ]);

            $card = ThreadAutomationData::for($thread, $this->person);

            expect($card['trigger'])->toBe('time')
                ->and($card['writeTools'])->toBe([
                    ['name' => 'analytics.archive_report', 'label' => 'Archive report', 'connection' => 'Analytics', 'isAllowed' => false],
                    ['name' => 'analytics.delete_report', 'label' => 'Delete report', 'connection' => 'Analytics', 'isAllowed' => true],
                ])
                ->and($card['tellsOthers'])->toBe(['Adam Berg', 'Priya Shah'])
                ->and($card['hasTeamAccount'])->toBeFalse()
                ->and($card['url'])->toBe(route('automations.show', $automation));

            ClaudeAccount::factory()->system()->create(['is_default' => true]);
            $automation->update(['is_active' => true, 'is_draft' => false]);

            expect(ThreadAutomationData::for($thread, $this->person))
                ->canTurnOn->toBeFalse()->writeTools->toBe([])->proposal->toBeNull()->hasTeamAccount->toBeTrue();
        },
        'has no card in a thread that proposed nothing' => function (): void {
            expect(ThreadAutomationData::for(($this->thread)(), $this->person))->toBeNull();
        },
        'shows the card by the access rule of the automation' => function (): void {
            $thread = ($this->thread)();
            $other = User::factory()->create();
            $admin = User::factory()->admin()->create();
            $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
            $automation = Automation::factory()->create([
                'thread_id' => $thread->id, 'name' => 'Weekly numbers', 'prompt' => 'My private prompt', 'is_draft' => false, 'is_active' => true,
                'created_by_user_id' => $this->person->id, 'claude_account_id' => $personal->id, 'is_private' => true,
            ]);

            expect(ThreadAutomationData::for($thread, $this->person)['what'])->toBe('My private prompt')
                ->and(ThreadAutomationData::for($thread, $other))->toBeNull()
                ->and(ThreadAutomationData::for($thread, $admin))->toBe(['id' => $automation->public_id, 'name' => 'Weekly numbers', 'isActive' => true, 'url' => route('automations.index')]);

            $automation->update(['is_active' => false, 'paused_reason' => 'Paused.']);

            expect(ThreadAutomationData::for($thread, $admin))->toBeNull()
                ->and(ThreadAutomationData::for($thread, $this->person)['canTurnOn'])->toBeTrue();

            $automation->update(['is_private' => false, 'claude_account_id' => null]);

            expect(ThreadAutomationData::for($thread, $other)['canTurnOn'])->toBeFalse();
        },
        'gives a row the people told, the connection of its check, and the account only to its owner' => function (): void {
            $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id, 'is_default' => true]);
            $connection = Connection::factory()->create(['name' => 'Analytics']);
            $priya = User::factory()->create(['name' => 'Priya Shah']);
            $automation = Automation::factory()->active()->check()->create(['created_by_user_id' => $this->person->id, 'claude_account_id' => $personal->id, 'is_private' => true, 'tell_user_ids' => [$priya->id]]);
            $automation->update(['check' => [...$automation->check, 'connectionId' => $connection->id]]);

            $own = AutomationRowData::for($automation, $this->person);

            // Only its person is told while it is private.
            expect($own['tell'])->toBe([['id' => $this->person->id, 'name' => 'Jane Cooper']])
                ->and($own['check']['connectionName'])->toBe('Analytics')
                ->and($own['triggerText'])->toBe('Every hour, checks if a number from Analytics is above 100')
                ->and(AutomationRowData::triggerText($automation))->toContain('from Analytics is')
                ->and($own['runsOn']['account']['id'])->toBe($personal->id)
                // Somebody else learns nothing but the name.
                ->and(AutomationRowData::for($automation, User::factory()->create()))->not->toHaveKey('runsOn');

            $proposed = Automation::factory()->create(['is_private' => true, 'claude_account_id' => $personal->id]);
            expect(AutomationRowData::for($proposed, User::factory()->create())['runsOn']['account'])->toBeNull();

            $connection->delete();
            expect(AutomationRowData::triggerText($automation))->toContain('from a connection is');
        },
        'gives a row its newest 24 runs, and the numbers of a check to who may use the connection' => function (): void {
            $connection = Connection::factory()->create(['access' => 'chosen']);
            $connection->users()->attach($this->person->id);
            $automation = Automation::factory()->active()->check()->create(['created_by_user_id' => $this->person->id]);
            $automation->update(['check' => [...$automation->check, 'connectionId' => $connection->id]]);
            $run = fn (AutomationRunState $state, int $reading) => AutomationRun::factory()->create(['automation_id' => $automation->id, 'state' => $state, ...$automation->readingColumns($reading)]);
            $oldest = $run(AutomationRunState::Result, 1);
            foreach (range(1, 22) as $unused) {
                $run(AutomationRunState::Failed, 2);
            }
            $run(AutomationRunState::Quiet, 80);
            $run(AutomationRunState::Result, 132);

            $row = AutomationRowData::for($automation, $this->person);

            expect($row['runs'])->toHaveCount(24)
                ->and(array_column($row['runs'], 'id'))->not->toContain($oldest->id)
                ->and(array_slice(array_column($row['readings'], 'value'), -2))->toBe([80.0, 132.0])
                ->and(array_slice(array_column($row['readings'], 'isFound'), -2))->toBe([false, true])
                ->and(AutomationRowData::for($automation, User::factory()->create())['readings'])->toBe([]);
        },
    ], [$this->person]);
});
