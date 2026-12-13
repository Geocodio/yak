<?php

use App\Ai\Agents\AutomationDraftAgent;
use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationTrigger;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->person = User::factory()->create();
});

it('a sentence becomes a draft and nothing runs', function () {
    AutomationDraftAgent::fake([json_encode([
        'name' => 'Weekly invites', 'prompt' => 'Summarise last week invites.', 'trigger' => 'time',
        'schedule' => ['every' => 'week', 'at' => '08:30', 'dayOfWeek' => 1], 'timezone' => 'Europe/Copenhagen', 'repository' => null,
    ])]);

    $this->actingAs($this->person)->post(route('automations.store'), ['text' => 'Every Monday morning, summarise invites'])->assertRedirect(route('automations.index'));

    $automation = Automation::query()->sole();

    expect($automation->is_draft)->toBeTrue()
        ->and($automation->is_active)->toBeFalse()
        ->and($automation->next_run_at)->toBeNull()
        ->and($automation->name)->toBe('Weekly invites')
        ->and($automation->schedule)->toBe(['every' => 'week', 'at' => '08:30', 'dayOfWeek' => 1])
        ->and($automation->timezone)->toBe('Europe/Copenhagen')
        ->and($automation->runs()->count())->toBe(0);
});

it('keeps the account, the model and the repository that the person picked next to the sentence', function () {
    AutomationDraftAgent::fake([json_encode(['name' => 'Nightly check', 'prompt' => 'Look.', 'trigger' => 'time', 'repository' => 'acme/docs'])]);
    $own = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
    Repository::factory()->create(['slug' => 'acme/api']);

    $this->actingAs($this->person)->post(route('automations.store'), ['text' => 'Check the jobs every night', 'repository' => 'acme/api', 'claude_account_id' => $own->id, 'model' => 'opus', 'effort' => 'high'])->assertRedirect();

    expect(Automation::query()->sole())->repository->toBe('acme/api')->claude_account_id->toBe($own->id)->model->toBe('opus')->effort->toBe('high');
});

it('refuses the personal account of somebody else and a repository that is not active', function () {
    $other = ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id]);
    Repository::factory()->create(['slug' => 'acme/old', 'is_active' => false]);

    $this->actingAs($this->person)->post(route('automations.store'), ['text' => 'Check the jobs', 'repository' => 'acme/old', 'claude_account_id' => $other->id])->assertSessionHasErrors(['repository', 'claude_account_id']);

    expect(Automation::query()->count())->toBe(0);
});

it('a draft that the agent could not read opens with an empty form', function () {
    AutomationDraftAgent::fake(fn () => throw new RuntimeException('model down'));

    $this->actingAs($this->person)->post(route('automations.store'), ['text' => 'Keep an eye on the queue'])->assertRedirect();

    $automation = Automation::query()->sole();

    expect($automation->name)->toBe('')
        ->and($automation->prompt)->toBe('Keep an eye on the queue')
        ->and($automation->trigger)->toBe(AutomationTrigger::Time)
        ->and($automation->is_draft)->toBeTrue();
});

it('propose_automation shows a card in the thread and a person turns it on', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id]);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'propose_automation', [
        'name' => 'Nightly check', 'what' => 'Look at the failed jobs.', 'trigger' => 'time',
        'schedule' => ['every' => 'day', 'at' => '02:00'], 'timezone' => 'UTC', 'tell' => [$this->person->email],
    ]));

    $card = ThreadAutomationData::for($thread, $this->person);

    expect($result->isError)->toBeFalse()
        ->and(Automation::query()->sole()->is_active)->toBeFalse()
        ->and($card)->toMatchArray(['name' => 'Nightly check', 'isActive' => false, 'canTurnOn' => true, 'triggerText' => 'Every day at 02:00 (UTC)']);

    $this->actingAs($this->person)->post(route('automations.toggle', $card['id']), ['on' => true, 'revision' => $card['revision']])->assertRedirect();

    $automation = Automation::query()->sole();

    expect($automation->is_active)->toBeTrue()
        ->and($automation->is_draft)->toBeFalse()
        ->and($automation->created_by_user_id)->toBe($this->person->id)
        ->and($automation->tell_user_ids)->toBe([$this->person->id])
        ->and($automation->next_run_at->isFuture())->toBeTrue()
        ->and(ThreadAutomationData::for($thread, $this->person)['isActive'])->toBeTrue();
});

it('the same call twice makes one draft', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id]);
    $call = new YakToolCall('c1', 'propose_automation', ['name' => 'Nightly check', 'what' => 'Look.', 'trigger' => 'call']);

    app(YakToolRouter::class)->handle($thread, $call);
    app(YakToolRouter::class)->handle($thread, new YakToolCall('c2', 'propose_automation', $call->input));

    expect(Automation::query()->count())->toBe(1);
});

it('a second proposal with the same name changes the draft and names the people it did not find', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id]);
    $jane = User::factory()->create(['name' => 'Jane Cooper']);
    $propose = fn (string $callId, array $input) => app(YakToolRouter::class)->handle($thread, new YakToolCall($callId, 'propose_automation', ['name' => 'Package check', 'trigger' => 'time', 'timezone' => 'UTC', ...$input]));
    $propose('c1', ['what' => 'List the old packages.', 'schedule' => ['every' => 'day', 'at' => '09:00']]);

    $result = $propose('c2', ['what' => 'Update the old packages.', 'schedule' => ['every' => 'week', 'at' => '08:00', 'day_of_week' => 1], 'tell' => ['jane cooper', 'Priya Shah']]);
    $draft = Automation::query()->sole();

    expect($result->isError)->toBeFalse()
        ->and($draft->prompt)->toBe('Update the old packages.')
        ->and($draft->schedule)->toBe(['every' => 'week', 'at' => '08:00', 'dayOfWeek' => 1])
        ->and($draft->tell_user_ids)->toBe([$jane->id])
        ->and($draft->is_draft)->toBeTrue()
        ->and($result->content)->toContain('changed')->toContain('Priya Shah')->not->toContain('jane cooper');
});

it('does not draft a second automation for one that a person has turned on', function () {
    $thread = Thread::factory()->create(['owner_user_id' => $this->person->id]);
    $automation = Automation::factory()->active()->time()->create(['name' => 'Package check', 'thread_id' => $thread->id, 'prompt' => 'List the old packages.']);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'propose_automation', ['name' => 'Package check', 'what' => 'Update them.', 'trigger' => 'call']));

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain('Automations page')
        ->and(Automation::query()->sole()->prompt)->toBe('List the old packages.')
        ->and($automation->refresh()->is_active)->toBeTrue();
});

it('an automation cannot name the internal workspace as its repository', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'is_active' => true]);

    $result = app(YakToolRouter::class)->handle(Thread::factory()->create(), new YakToolCall('c1', 'propose_automation', ['name' => 'Check', 'what' => 'Look.', 'trigger' => 'call', 'repo' => Repository::workspace()->slug]));

    expect($result->isError)->toBeTrue()->and($result->content)->toContain('acme/app')->and(Automation::query()->count())->toBe(0);
});

it('answers with a sentence when a check names a tool that does not only read', function () {
    $thread = Thread::factory()->create();
    Connection::factory()->create(['slug' => 'analytics', 'tools' => [['name' => 'delete_report', 'description' => '', 'inputSchema' => []]]]);

    $result = app(YakToolRouter::class)->handle($thread, new YakToolCall('c1', 'propose_automation', [
        'name' => 'Check', 'what' => 'Watch.', 'trigger' => 'check',
        'check' => ['connection' => 'analytics', 'tool' => 'delete_report', 'arguments' => [], 'path' => 'n', 'every_minutes' => 60, 'rule' => ['kind' => 'above', 'value' => 1]],
    ]));

    expect($result->isError)->toBeTrue()->and(Automation::query()->count())->toBe(0);
});

it('refuses to turn on a draft that is not ready or on an account that is not the person own', function () {
    $draft = Automation::factory()->create(['name' => '', 'created_by_user_id' => $this->person->id]);
    $this->actingAs($this->person)->post(route('automations.toggle', $draft), ['on' => true, 'revision' => $draft->refresh()->revision()])->assertSessionHasErrors('name');

    $draft->update(['name' => 'Report', 'claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => User::factory()->create()->id])->id]);
    $this->actingAs($this->person)->post(route('automations.toggle', $draft), ['on' => true, 'revision' => $draft->refresh()->revision()])->assertSessionHasErrors('claude_account_id');

    expect($draft->refresh()->is_active)->toBeFalse();
});

it('lets only the person who turned it on and admins change it', function () {
    $automation = Automation::factory()->active()->create(['created_by_user_id' => $this->person->id]);
    $stranger = User::factory()->create();
    $admin = User::factory()->create(['is_admin' => true]);

    $this->actingAs($stranger)->patch(route('automations.update', $automation), ['name' => 'Mine now'])->assertForbidden();
    $this->actingAs($stranger)->delete(route('automations.destroy', $automation))->assertForbidden();
    $this->actingAs($admin)->patch(route('automations.update', $automation), ['name' => 'Renamed'])->assertRedirect();

    expect($automation->refresh()->name)->toBe('Renamed');
});

it('shows an automation on a personal account only to its creator and admins', function () {
    $personal = ClaudeAccount::factory()->create(['owner_user_id' => $this->person->id]);
    Automation::factory()->active()->create(['created_by_user_id' => $this->person->id, 'claude_account_id' => $personal->id, 'name' => 'Private one']);
    Automation::factory()->active()->create(['created_by_user_id' => $this->person->id, 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id, 'name' => 'Shared one']);

    $names = fn (User $user): array => collect($this->actingAs($user)->get(route('automations.index'))->viewData('page')['props']['automations'])->pluck('name')->sort()->values()->all();

    expect($names($this->person))->toBe(['Private one', 'Shared one'])
        ->and($names(User::factory()->create()))->toBe(['Shared one'])
        ->and($names(User::factory()->create(['is_admin' => true])))->toBe(['Private one', 'Shared one']);
});
