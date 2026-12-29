<?php

use App\Ai\Agents\AutomationDraftAgent;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationTrigger;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationSchedule;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create();
    $this->read = fn (array|string $answer) => AutomationDraftAgent::fake([is_string($answer) ? $answer : json_encode($answer)]);
    $this->store = fn (array $data) => $this->actingAs($this->person)->post(route('automations.store'), $data);
    $this->thread = fn (): Thread => Thread::factory()->create(['owner_user_id' => $this->person->id]);
    $this->propose = fn (Thread $thread, array $input): YakToolResult => app(YakToolRouter::class)->handle($thread, new YakToolCall((string) Str::uuid(), 'propose_automation', $input));
});

it('drafts an automation from a sentence or a proposal and starts nothing', function () {
    accessAreaScenarios([
        'turns a sentence into a draft and runs nothing' => function (): void {
            ($this->read)('Here it is: ' . json_encode([
                'name' => str_repeat('n', 121), 'prompt' => 'Summarise last week invites.', 'trigger' => 'call',
                'schedule' => ['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1]], 'timezone' => 'Europe/Copenhagen', 'repository' => null,
            ]) . ' Done.');

            ($this->store)(['text' => 'Every Monday morning, summarise invites', 'timezone' => 'America/New_York'])->assertRedirect(route('automations.index'));

            expect(Automation::query()->sole())
                ->is_draft->toBeTrue()->is_active->toBeFalse()->next_run_at->toBeNull()
                ->name->toBe(str_repeat('n', 120))
                ->prompt->toBe('Summarise last week invites.')
                ->trigger->toBe(AutomationTrigger::Call)
                ->schedule->toBe(['every' => 'week', 'at' => '08:30', 'daysOfWeek' => [1]])
                ->daily_limit->toBe(4)
                ->is_private->toBeTrue()
                ->timezone->toBe('Europe/Copenhagen')
                ->created_by_user_id->toBe($this->person->id)
                ->tell_user_ids->toBe([$this->person->id])
                ->and(Automation::query()->sole()->runs()->count())->toBe(0);
        },
        ...accessAreaRows('reads the time in the time zone of the person when the sentence names none', [
            'from the browser' => [null, 'America/New_York', 'America/New_York'],
            'from the sentence first' => ['Asia/Tokyo', 'America/New_York', 'Asia/Tokyo'],
            'a browser with an unknown zone' => [null, 'Mars/Olympus', 'UTC'],
        ], function (?string $named, ?string $browser, string $expected): void {
            ($this->read)(['name' => 'Morning check', 'prompt' => 'Look.', 'trigger' => 'time', 'timezone' => $named]);

            ($this->store)(['text' => 'Every morning at 8', 'timezone' => $browser])->assertSessionHasNoErrors();

            expect(Automation::query()->sole()->timezone)->toBe($expected);
        }),
        'lets an hourly automation run the whole day' => function (): void {
            ($this->read)(['name' => 'Queue check', 'prompt' => 'Look.', 'trigger' => 'time', 'schedule' => ['every' => 'hour', 'at' => '00:00']]);

            ($this->store)(['text' => 'Check the queue every hour'])->assertSessionHasNoErrors();

            expect(Automation::query()->sole()->daily_limit)->toBe(24);
        },
        'makes a draft for the team only on a shared account' => function (): void {
            AutomationDraftAgent::fake(fn () => json_encode(['name' => 'Morning check', 'prompt' => 'Look.', 'trigger' => 'time']));
            $own = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
            $shared = ClaudeAccount::factory()->system()->create();
            $store = fn (int $account) => ($this->store)(['text' => 'Check the jobs', 'is_private' => false, 'claude_account_id' => $account]);

            $store($own->id)->assertSessionHasErrors('claude_account_id');
            $store($shared->id)->assertSessionHasNoErrors();

            expect(Automation::query()->sole())->is_private->toBeFalse()->claude_account_id->toBe($shared->id);
        },
        'keeps what the person picked next to the sentence over what the agent reads' => function (): void {
            ($this->read)(['name' => 'Nightly check', 'prompt' => 'Look.', 'trigger' => 'time', 'repository' => 'acme/docs']);
            $own = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
            Repository::factory()->create(['slug' => 'acme/api']);

            ($this->store)(['text' => 'Check the jobs every night', 'repository' => 'acme/api', 'claude_account_id' => $own->id, 'model' => 'opus', 'effort' => 'high'])->assertRedirect();

            expect(Automation::query()->sole())->repository->toBe('acme/api')->claude_account_id->toBe($own->id)->model->toBe('opus')->effort->toBe('high');
        },
        'refuses the personal account of somebody else and a repository that is not active' => function (): void {
            $other = ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id]);
            Repository::factory()->create(['slug' => 'acme/old', 'is_active' => false]);

            ($this->store)(['text' => 'Check the jobs', 'repository' => 'acme/old', 'claude_account_id' => $other->id])->assertSessionHasErrors(['repository', 'claude_account_id']);

            expect(Automation::query()->count())->toBe(0);
        },
        ...accessAreaRows('opens an empty form with the sentence when the agent could not read it', [
            'the model is down' => [fn () => throw new RuntimeException('model down')],
            'an answer without fields' => [fn () => 'I do not know.'],
        ], function (Closure $answer): void {
            AutomationDraftAgent::fake($answer);

            ($this->store)(['text' => ' Keep an eye on the queue '])->assertRedirect();

            expect(Automation::query()->sole())
                ->name->toBe('')
                ->prompt->toBe('Keep an eye on the queue')
                ->trigger->toBe(AutomationTrigger::Time)
                ->is_draft->toBeTrue();
        }),
        'shows a proposal as a card in the thread that a person turns on' => function (): void {
            $thread = ($this->thread)();

            $result = ($this->propose)($thread, ['name' => 'Nightly check', 'what' => 'Look at the failed jobs.', 'trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '02:00'], 'timezone' => 'UTC', 'tell' => [$this->person->email]]);
            $card = ThreadAutomationData::for($thread, $this->person);

            expect($result->isError)->toBeFalse()
                ->and(Automation::query()->sole()->is_active)->toBeFalse()
                ->and($card)->toMatchArray(['name' => 'Nightly check', 'isActive' => false, 'canTurnOn' => true, 'schedule' => ['every' => 'day', 'at' => '02:00'], 'timezone' => 'UTC', 'isDraft' => true, 'isPrivate' => true, 'tellsOthers' => []]);

            $this->actingAs($this->person)->post(route('automations.toggle', $card['id']), ['on' => true, 'revision' => $card['revision']])->assertRedirect();

            expect(Automation::query()->sole())
                ->is_active->toBeTrue()->is_draft->toBeFalse()
                ->created_by_user_id->toBe($this->person->id)
                ->tell_user_ids->toBe([$this->person->id])
                ->next_run_at->isFuture()->toBeTrue()
                ->and(ThreadAutomationData::for($thread, $this->person)['isActive'])->toBeTrue();
        },
        'makes one draft of the same call twice' => function (): void {
            $thread = ($this->thread)();
            $input = ['name' => 'Nightly check', 'what' => 'Look.', 'trigger' => 'call'];

            ($this->propose)($thread, $input);
            ($this->propose)($thread, $input);

            expect(Automation::query()->count())->toBe(1);
        },
        'changes the draft of the same name and names the people it did not find' => function (): void {
            $thread = ($this->thread)();
            $jane = User::factory()->create(['name' => 'Jane Cooper']);
            $sam = User::factory()->create(['email' => 'sam@example.com']);
            $propose = fn (array $input) => ($this->propose)($thread, ['name' => 'Package check', 'trigger' => 'time', 'timezone' => 'UTC', ...$input]);
            $propose(['what' => 'List the old packages.', 'schedule' => ['every' => 'day', 'at' => '09:00']]);

            $result = $propose(['what' => 'Update the old packages.', 'schedule' => ['every' => 'week', 'at' => '08:00', 'days_of_week' => [4, 1]], 'tell' => ['jane cooper', 'SAM@example.com', 'Priya Shah']]);

            expect($result->isError)->toBeFalse()
                ->and(Automation::query()->sole())
                ->prompt->toBe('Update the old packages.')
                ->schedule->toBe(['every' => 'week', 'at' => '08:00', 'daysOfWeek' => [1, 4]])
                ->tell_user_ids->toBe([$jane->id, $sam->id])
                ->is_draft->toBeTrue()
                ->and($result->content)->toContain('changed', 'Priya Shah')->not->toContain('jane cooper')->not->toContain('SAM@example.com');
        },
        'keeps a long name short and leaves an unknown time zone for the person who turns it on' => function (): void {
            ($this->propose)(($this->thread)(), ['name' => str_repeat('n', 121), 'what' => 'Look.', 'trigger' => 'call', 'timezone' => 'Mars/Olympus']);

            expect(Automation::query()->sole())->name->toBe(str_repeat('n', 120))->timezone->toBeNull()->schedule->toBeNull();
        },
        'reads a check with its defaults' => function (): void {
            $connection = Connection::factory()->create(['slug' => 'analytics', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);

            $result = ($this->propose)(($this->thread)(), ['name' => 'Check', 'what' => 'Watch.', 'trigger' => 'check', 'check' => ['connection' => 'analytics', 'tool' => 'read_report', 'path' => 'n']]);

            expect($result->isError)->toBeFalse()
                ->and(Automation::query()->sole()->check)->toBe(['connectionId' => $connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'n', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 0, 'window' => 5]]);
        },
        'does not draft a second automation for one that a person has turned on' => function (): void {
            $thread = ($this->thread)();
            $automation = Automation::factory()->active()->time()->create(['name' => 'Package check', 'thread_id' => $thread->id, 'prompt' => 'List the old packages.']);

            $result = ($this->propose)($thread, ['name' => 'Package check', 'what' => 'Update them.', 'trigger' => 'call']);

            expect($result->isError)->toBeTrue()
                ->and($result->content)->toContain('Automations page')
                ->and(Automation::query()->sole()->prompt)->toBe('List the old packages.')
                ->and($automation->refresh()->is_active)->toBeTrue();
        },
        ...accessAreaRows('answers a proposal that cannot be used with a sentence and drafts nothing', [
            'no name' => [['name' => ' '], 'propose_automation needs a name, what to do and a trigger'],
            'nothing to do' => [['what' => ''], 'propose_automation needs a name, what to do and a trigger'],
            'an unknown trigger' => [['trigger' => 'sometimes'], 'propose_automation needs a name, what to do and a trigger'],
            'the internal workspace' => [['repo' => 'the workspace'], 'is not an active repository. The active ones are: acme/app.'],
            'a check without a connection' => [['trigger' => 'check', 'check' => ['connection' => 'nothing']], 'A check needs a connection that exists. Name it by its slug.'],
            'a check with a tool that writes' => [['trigger' => 'check', 'check' => ['connection' => 'analytics', 'tool' => 'delete_report']], 'delete_report does not say that it only reads. A check can only call a tool that reads.'],
        ], function (array $input, string $sentence): void {
            Repository::factory()->create(['slug' => 'acme/app']);
            Connection::factory()->create(['slug' => 'analytics', 'tools' => [['name' => 'delete_report', 'description' => '', 'inputSchema' => []]]]);
            $input = array_replace(['name' => 'Check', 'what' => 'Look.', 'trigger' => 'call'], $input);
            isset($input['repo']) && $input['repo'] === 'the workspace' && $input['repo'] = Repository::workspace()->slug;

            $result = ($this->propose)(($this->thread)(), $input);

            expect($result->isError)->toBeTrue()->and($result->content)->toContain($sentence)->and(Automation::query()->count())->toBe(0);
        }),
    ], [$this->person]);
});

it('keeps a time zone under the old name that a browser reports', function () {
    ($this->read)(['name' => 'Morning check', 'prompt' => 'Look.', 'trigger' => 'time']);

    ($this->store)(['text' => 'Every morning at 8', 'timezone' => 'Asia/Calcutta'])->assertSessionHasNoErrors();

    expect(Automation::query()->sole()->timezone)->toBe('Asia/Calcutta');
})->skip(fn (): bool => ! in_array('Asia/Calcutta', AutomationSchedule::timezones(), true), 'PHP on this machine does not know Asia/Calcutta; on Ubuntu, install tzdata-legacy.');
