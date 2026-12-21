<?php

use App\DataTransferObjects\YakToolResult;
use App\Enums\AutomationEffectKind;
use App\Enums\AutomationSuggestionState;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationSuggestions;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\Guardrails;
use App\Services\Automations\Prompt\SuggestionsSection;
use App\Services\Automations\Tools\SuggestChangeHandler;

beforeEach(function () {
    // An active automation must stay ready to run when a suggestion changes it, so it needs an account.
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->owner = User::factory()->create();
    $this->automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id, 'tell_user_ids' => [$this->owner->id], 'repositories' => ['acme/widgets']]);
    $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/widgets']);
    $this->thread = Thread::factory()->create(['automation_run_id' => $this->run->id]);
    $this->notice = $this->mock(AutomationNotice::class);
});

function suggest(Thread $thread, array $input): YakToolResult
{
    return app(SuggestChangeHandler::class)->handle($thread, $input + ['why' => 'It hit the limit.']);
}

it('saves a suggestion, records it in the ledger and tells the owner', function () {
    $this->notice->shouldReceive('suggestion')->once();

    $result = suggest($this->thread, ['setting' => 'runs_per_day', 'from' => '4', 'to' => '6', 'evidence' => 'Three days in a row.']);

    $suggestion = AutomationSuggestion::query()->firstOrFail();
    expect($result->isError)->toBeFalse()
        ->and($suggestion->setting)->toBe('runs_per_day')
        ->and($suggestion->to)->toBe(6)
        ->and($suggestion->from)->toBe(4)
        ->and($suggestion->state)->toBe(AutomationSuggestionState::Open)
        ->and($suggestion->automation_run_id)->toBe($this->run->id)
        ->and($this->automation->effects()->where('kind', AutomationEffectKind::SuggestionMade)->count())->toBe(1);
});

it('refuses with a sentence the run can act on', function (array $input, string $sentence) {
    $this->notice->shouldReceive('suggestion')->never();

    $result = suggest($this->thread, $input);

    expect($result->isError)->toBeTrue()->and($result->content)->toContain($sentence)->and(AutomationSuggestion::query()->count())->toBe(0);
})->with([
    'unknown setting' => [['setting' => 'prompt', 'to' => '"x"'], 'not a setting you may suggest'],
    'bad json' => [['setting' => 'runs_per_day', 'to' => 'six'], 'valid JSON'],
    'not a number' => [['setting' => 'runs_per_day', 'to' => '"six"'], 'whole number'],
    'above what Yak allows' => [['setting' => 'runs_per_day', 'to' => '500'], 'most Yak allows'],
    'bad start mode' => [['setting' => 'start_mode', 'to' => '"always"'], 'start_mode is one of'],
    'repository not connected' => [['setting' => 'repositories', 'to' => '["acme/secret"]'], 'never grants access'],
    'connection that does not exist' => [['setting' => 'allowed_writes', 'to' => '["nowhere.write"]'], 'added by an admin first'],
    'same as now' => [['setting' => 'runs_per_day', 'to' => '4'], 'already set'],
    'bad event kind' => [['setting' => 'event_trigger', 'to' => '{"kinds":["nope"]}'], 'list of event kinds'],
]);

it('allows one open suggestion per setting', function () {
    $this->notice->shouldReceive('suggestion')->once();

    suggest($this->thread, ['setting' => 'runs_per_day', 'to' => '6']);
    $second = suggest($this->thread, ['setting' => 'runs_per_day', 'to' => '8']);

    expect($second->isError)->toBeTrue()->and($second->content)->toContain('open already')
        ->and(AutomationSuggestion::query()->count())->toBe(1);
});

it('does not suggest again for 30 days after a dismissal', function () {
    AutomationSuggestion::factory()->dismissed('Too costly')->create(['automation_id' => $this->automation->id, 'setting' => 'runs_per_day', 'decided_at' => now()->subDays(10)]);

    $refused = suggest($this->thread, ['setting' => 'runs_per_day', 'to' => '6']);
    expect($refused->isError)->toBeTrue()->and($refused->content)->toContain('Too costly');

    $this->notice->shouldReceive('suggestion')->once();
    $this->travel(21)->days();
    expect(suggest($this->thread, ['setting' => 'runs_per_day', 'to' => '6'])->isError)->toBeFalse();
});

it('refuses a thread that is not a run', function () {
    expect(suggest(Thread::factory()->create(), ['setting' => 'runs_per_day', 'to' => '6'])->isError)->toBeTrue();
});

it('tells the run it may suggest, and what waits already, but not a draft that is only tried', function () {
    expect(app(SuggestionsSection::class)->render(AutomationRun::factory()->create()))->toBe('');

    AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'setting' => 'start_mode']);

    $text = app(SuggestionsSection::class)->render($this->run);

    expect($text)->toContain('suggest_change')->toContain('runs_per_day')->toContain('do not suggest these again: start_mode');
});

it('applies an accepted suggestion through the versions service as the person who accepts', function () {
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id, 'setting' => 'runs_per_day', 'from' => 4, 'to' => 6]);
    $versions = $this->mock(AutomationVersions::class);
    $versions->shouldReceive('save')->once()->withArgs(fn (Automation $automation, array $changes, User $actor, ?string $note, ?AutomationRun $source) => $automation->is($this->automation) && $changes === ['daily_limit' => 6] && $actor->is($this->owner) && $source?->is($this->run))->andReturn($this->automation);

    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertRedirect();

    expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Accepted)->and($suggestion->decided_by_user_id)->toBe($this->owner->id)
        ->and($this->automation->refresh()->last_attended_at)->not->toBeNull();

    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertSessionHas('error');
});

it('puts an accepted batch on the When box of an event automation, where the drain reads it', function () {
    $this->automation->update(['trigger' => 'event', 'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'each']]);
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id, 'setting' => 'event_batch', 'from' => 'each', 'to' => 'hour']);

    expect(app(AutomationSuggestions::class)->current($this->automation->refresh(), 'event_batch'))->toBe('each');

    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertSessionHasNoErrors();

    expect($this->automation->refresh()->event_trigger)->toBe(['kinds' => ['pull_request.merged'], 'batch' => 'hour'])
        ->and($this->automation->guardrails['event_batch'] ?? null)->toBeNull();
});

it('stores a suggested schedule in the shape a person saves, with the days the agent named', function () {
    expect(app(AutomationSuggestions::class)->normalize('schedule', ['every' => 'week', 'at' => '07:30', 'days_of_week' => [2, 4]]))
        ->toBe(['value' => ['every' => 'week', 'at' => '07:30', 'daysOfWeek' => [2, 4]], 'refusal' => null]);
});

it('lets only an admin accept a limit above the team ceiling and raises the ceiling', function () {
    app(Guardrails::class)->saveTeam([], ['runs_per_day' => 6]);
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'setting' => 'runs_per_day', 'to' => 9]);

    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertForbidden();
    expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Open);

    $admin = User::factory()->admin()->create();
    $this->actingAs($admin)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertRedirect();

    expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Accepted)
        ->and(app(Guardrails::class)->ceilings()['runs_per_day'])->toBe(9)
        ->and($this->automation->refresh()->daily_limit)->toBe(9);
});

it('never grants a repository that Yak does not have', function () {
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'setting' => 'repositories', 'from' => ['acme/widgets'], 'to' => ['acme/widgets', 'acme/secret']]);
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_active' => true]);

    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertStatus(422);
    expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Open);

    Repository::factory()->create(['slug' => 'acme/secret', 'is_active' => true]);
    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertRedirect();
    expect($this->automation->refresh()->repositories)->toBe(['acme/widgets', 'acme/secret'])->and($this->automation->repository_mode->value)->toBe('list');
});

it('narrows an all-repositories card to the one repository a suggestion names', function () {
    $this->automation->update(['repository_mode' => 'all', 'repositories' => null]);
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_active' => true]);
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'setting' => 'repositories', 'from' => null, 'to' => ['acme/widgets']]);

    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertRedirect();

    expect($this->automation->refresh()->repositories)->toBe(['acme/widgets'])->and($this->automation->repository_mode->value)->toBe('one');
});

it('lets only a person who may use the connection allow its write tool', function () {
    $connection = Connection::factory()->create(['slug' => 'tracker', 'access' => 'chosen']);
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'setting' => 'allowed_writes', 'from' => [], 'to' => ['tracker.save_issue']]);

    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertForbidden();

    $connection->users()->attach($this->owner->id);
    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertRedirect();
    expect($this->automation->refresh()->allowed_writes)->toBe(['tracker.save_issue']);
});

it('dismisses with a reason that becomes the next version of the memory', function () {
    AutomationMemoryVersion::factory()->content('Known: the weekly report is late on Mondays.')->create(['automation_id' => $this->automation->id, 'repository' => 'acme/widgets', 'number' => 3]);
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id, 'setting' => 'runs_per_day']);

    $this->actingAs($this->owner)->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]), ['reason' => 'Costs too much'])->assertRedirect();

    $memory = AutomationMemoryVersion::query()->where('automation_id', $this->automation->id)->orderByDesc('number')->first();
    expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Dismissed)->and($suggestion->dismiss_reason)->toBe('Costs too much')
        ->and($memory->number)->toBe(4)->and($memory->content)->toContain('weekly report is late')->toContain('Costs too much')
        ->and($memory->sha256)->toBe(hash('sha256', $memory->content))->and($memory->created_by_user_id)->toBe($this->owner->id);
});

it('leaves a dismissal out of a memory it does not fit in, so no note of a person is cut', function () {
    $full = '# Start' . str_repeat('x', 7990);
    AutomationMemoryVersion::factory()->content($full)->create(['automation_id' => $this->automation->id, 'repository' => 'acme/widgets', 'number' => 3]);
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $this->run->id, 'setting' => 'runs_per_day']);

    $this->actingAs($this->owner)->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]), ['reason' => 'Costs too much'])->assertRedirect();

    expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Dismissed)
        ->and(AutomationMemoryVersion::query()->where('automation_id', $this->automation->id)->orderByDesc('number')->first()->content)->toBe($full);
});

it('dismisses without a reason and writes nothing to memory', function () {
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'setting' => 'runs_per_day']);

    $this->actingAs($this->owner)->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]))->assertRedirect();

    expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Dismissed)->and(AutomationMemoryVersion::query()->count())->toBe(0);
});

it('keeps people out who may not change the automation, and suggestions of other automations', function () {
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id]);
    $foreign = AutomationSuggestion::factory()->create();

    $this->actingAs(User::factory()->create())->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]))->assertForbidden();
    $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $foreign]))->assertNotFound();
});

it('lets only the person the automation acts for allow repositories or writes, not even an admin', function (string $setting, array $to) {
    Repository::factory()->create(['slug' => 'acme/secret', 'is_active' => true]);
    $suggestion = AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'setting' => $setting, 'from' => [], 'to' => $to]);

    $this->actingAs(User::factory()->admin()->create())->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertForbidden();

    expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Open)
        ->and(app(AutomationSuggestions::class)->refusalToAccept($suggestion, User::factory()->admin()->create())[1])->toBe('Only the person this automation acts for can allow this, because its runs act in their name.');
})->with([['repositories', ['acme/secret']], ['allowed_writes', ['tracker.save_issue']]]);
