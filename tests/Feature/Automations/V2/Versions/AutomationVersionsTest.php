<?php

use App\Enums\AutomationTrigger;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationVersion;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationSwitch;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\Guardrails;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Queue::fake();
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->owner = User::factory()->create();
    $this->admin = User::factory()->admin()->create();
    $this->versions = app(AutomationVersions::class);
    $this->automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->owner->id, 'prompt' => "Line one\nLine two"]);
});

it('makes version 1 on the first change and one more only when the card changes', function () {
    $this->versions->save($this->automation, ['name' => 'Renamed'], $this->owner);
    $this->versions->save($this->automation, ['name' => 'Renamed', 'tell_user_ids' => []], $this->owner);
    $this->versions->save($this->automation, ['name' => '  Renamed  '], $this->owner);

    $numbers = $this->automation->versions()->orderBy('number')->get();

    expect($numbers->pluck('number')->all())->toBe([1, 2])
        ->and($numbers[1]->parent_number)->toBe(1)
        ->and($this->automation->refresh()->current_version_id)->toBe($numbers[1]->id)
        ->and($this->automation->revision())->toBe($numbers[1]->card_hash);
});

it('keeps an automation on when somebody else tightens it, and switches it off when they loosen it', function (array $changes, bool $isOff) {
    $this->automation->update(['daily_limit' => 4, 'start_mode' => 'draft', 'repository_mode' => 'list', 'repositories' => ['a/one'], 'steps' => [['step' => 'flaky_tests']], 'outcomes' => ['threads' => 'draft'], 'allowed_writes' => ['x.y'], 'guardrails' => ['runs_per_day' => 4]]);
    $this->versions->snapshot($this->automation, $this->owner);
    $this->automation->update(['consented_version_id' => $this->automation->current_version_id]);

    $this->versions->save($this->automation, $changes, $this->admin);

    expect($this->automation->refresh()->is_active)->toBe(! $isOff);
})->with([
    'lower limit' => [['daily_limit' => 2], false],
    'raised limit' => [['daily_limit' => 8], true],
    'start never' => [['start_mode' => 'never'], false],
    'start by itself' => [['start_mode' => 'by_itself'], true],
    'fewer repositories' => [['repositories' => []], false],
    'more repositories' => [['repositories' => ['a/one', 'a/two']], true],
    'all repositories' => [['repository_mode' => 'all'], true],
    'another step' => [['steps' => [['step' => 'flaky_tests'], ['step' => 'ci_timing']]], true],
    'no step, so no gate' => [['steps' => []], true],
    'other step settings' => [['steps' => [['step' => 'flaky_tests', 'settings' => ['days' => 30]]]], true],
    'higher outcome' => [['outcomes' => ['threads' => 'by_itself']], true],
    'lower outcome' => [['outcomes' => ['threads' => 'never']], false],
    'a new outcome kind at the default' => [['outcomes' => ['threads' => 'draft', 'plans' => 'draft']], false],
    'a new outcome kind by itself' => [['outcomes' => ['threads' => 'draft', 'plans' => 'by_itself']], true],
    'a never level removed' => [['outcomes' => []], false],
    'a repository allowed more runs' => [['guardrails' => ['runs_per_day' => 4, 'repositories' => ['a/one' => ['runs_per_day' => 6]]]], true],
    'a repository allowed fewer runs' => [['guardrails' => ['runs_per_day' => 4, 'repositories' => ['a/one' => ['runs_per_day' => 2]]]], false],
    'a repository allowed more open threads' => [['guardrails' => ['open_at_once' => 5, 'repositories' => ['a/one' => ['open_at_once' => 8]]]], true],
    'a repository allowed fewer open threads' => [['guardrails' => ['open_at_once' => 5, 'repositories' => ['a/one' => ['open_at_once' => 2]]]], false],
    'another write' => [['allowed_writes' => ['x.y', 'x.z']], true],
    'fewer writes' => [['allowed_writes' => []], false],
    'raised guardrail' => [['guardrails' => ['runs_per_day' => 6]], true],
    'more threads per run' => [['guardrails' => ['runs_per_day' => 4, 'threads_per_run' => 9]], true],
    'fewer threads per run' => [['guardrails' => ['runs_per_day' => 4, 'threads_per_run' => 1]], false],
    'more closed pull requests before a pause' => [['guardrails' => ['runs_per_day' => 4, 'merge_rate_closed' => 9]], true],
    'fewer closed pull requests before a pause' => [['guardrails' => ['runs_per_day' => 4, 'merge_rate_closed' => 1]], false],
    'more failures before a pause' => [['guardrails' => ['runs_per_day' => 4, 'failure_pause' => 9]], true],
    'fewer failures before a pause' => [['guardrails' => ['runs_per_day' => 4, 'failure_pause' => 1]], false],
    'more days without attention' => [['guardrails' => ['runs_per_day' => 4, 'attention_days' => 90]], true],
    'fewer days without attention' => [['guardrails' => ['runs_per_day' => 4, 'attention_days' => 1]], false],
    'lowered guardrail' => [['guardrails' => ['runs_per_day' => 2]], false],
    'longer same work wait' => [['guardrails' => ['same_work_days' => 60]], false],
    'shorter same work wait' => [['guardrails' => ['same_work_days' => 3]], true],
    'a new prompt' => [['prompt' => 'Something else'], true],
    'a shorter merge-rate window' => [['guardrails' => ['runs_per_day' => 4, 'merge_rate_window' => 2]], true],
    'a longer merge-rate window' => [['guardrails' => ['runs_per_day' => 4, 'merge_rate_window' => 20]], false],
    'changed event filters' => [['event_trigger' => ['kinds' => [], 'batch' => 'each', 'filters' => ['labels' => ['bug']]]], true],
    'only the name' => [['name' => 'New name'], false],
]);

it('counts clearing the batch of the When box as loosening when the team default batches less', function () {
    app(Guardrails::class)->saveTeam(['event_batch' => 'each'], []);
    $this->automation->update(['trigger' => 'event', 'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'day']]);
    $this->versions->snapshot($this->automation, $this->owner);
    $this->automation->update(['consented_version_id' => $this->automation->current_version_id]);

    $this->versions->save($this->automation, ['event_trigger' => ['kinds' => ['pull_request.merged']]], $this->admin);

    expect($this->automation->refresh()->is_active)->toBeFalse();
});

it('lets the person it acts for loosen it and keeps it on, as the new consent', function () {
    $this->versions->save($this->automation, ['daily_limit' => 20], $this->owner);

    $automation = $this->automation->refresh();

    expect($automation->is_active)->toBeTrue()->and($automation->consented_version_id)->toBe($automation->current_version_id);

    $this->versions->save($automation, ['daily_limit' => 30], $this->admin);

    expect($automation->refresh()->is_active)->toBeFalse();
});

it('counts a loosening against the consented version, not the one before', function () {
    $this->versions->save($this->automation, ['daily_limit' => 10], $this->owner);
    $this->versions->save($this->automation, ['daily_limit' => 6], $this->admin);
    $this->versions->save($this->automation, ['daily_limit' => 8], $this->admin);

    expect($this->automation->refresh()->is_active)->toBeTrue();

    $this->versions->save($this->automation, ['daily_limit' => 11], $this->admin);

    expect($this->automation->refresh()->is_active)->toBeFalse();
});

it('records the consent when somebody turns it on', function () {
    $this->automation->update(['is_active' => false, 'is_draft' => true]);
    $this->versions->save($this->automation, ['name' => 'Before'], $this->owner);

    $this->actingAs($this->admin)->post(route('automations.toggle', $this->automation), ['on' => true, 'revision' => $this->automation->refresh()->revision(), 'allowedWrites' => ['a.b']]);

    $automation = $this->automation->refresh();

    expect($automation->is_active)->toBeTrue()
        ->and($automation->consented_version_id)->toBe($automation->current_version_id)
        ->and($automation->consentedVersion->card['allowed_writes'])->toBe(['a.b'])
        ->and($automation->created_by_user_id)->toBe($this->admin->id);
});

it('clamps guardrails, drops unknown keys and keeps the source run', function () {
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id]);

    $this->versions->save($this->automation, ['guardrails' => ['runs_per_day' => 99, 'nonsense' => 1]], $this->owner, 'From a suggestion', $run);

    $version = $this->automation->refresh()->currentVersion;

    expect($version->card['guardrails'])->toBe(['runs_per_day' => 48])->and($version->note)->toBe('From a suggestion')->and($version->source_run_id)->toBe($run->id);
});

it('restores an earlier version as a new one', function () {
    $this->versions->save($this->automation, ['name' => 'First'], $this->owner);
    $first = $this->automation->versions()->orderByDesc('number')->first();
    $this->versions->save($this->automation, ['name' => 'Second', 'daily_limit' => 3], $this->owner);

    $this->versions->restore($this->automation, $first, $this->owner);

    $automation = $this->automation->refresh();

    expect($automation->name)->toBe('First')->and($automation->daily_limit)->toBe(4)
        ->and($automation->versions()->count())->toBe(4)
        ->and($automation->currentVersion->note)->toBe('Restored version 2');
});

it('restores a version with nothing allowed as empty lists, not as nothing at all', function () {
    $this->versions->save($this->automation, ['allowed_writes' => [], 'tell_user_ids' => []], $this->owner);
    $empty = $this->automation->versions()->orderByDesc('number')->first();
    $this->versions->save($this->automation, ['allowed_writes' => ['github.add_label'], 'tell_user_ids' => [$this->owner->id]], $this->owner);

    $this->versions->restore($this->automation, $empty, $this->owner);

    $automation = $this->automation->refresh();

    expect($automation->allowed_writes)->toBe([])->and($automation->tell_user_ids)->toBe([])
        ->and($this->actingAs($this->owner)->get(route('automations.show', $automation))->assertOk()->inertiaProps('automation.allowedWrites'))->toBe([]);
});

it('diffs the prompt by line and lists the changed settings in words', function () {
    $this->versions->save($this->automation, ['name' => 'A'], $this->owner);
    $this->versions->save($this->automation, ['prompt' => "Line one\nLine three", 'daily_limit' => 6, 'steps' => [['step' => 'flaky_tests']], 'repositories' => ['a/one'], 'outcomes' => ['threads' => 'draft']], $this->owner);
    [$from, $to] = $this->automation->versions()->orderByDesc('number')->take(2)->get()->reverse()->values()->all();

    $diff = $this->versions->diff($from, $to);

    expect($diff['prompt'])->toBe([['type' => 'same', 'text' => 'Line one'], ['type' => 'add', 'text' => 'Line three'], ['type' => 'remove', 'text' => 'Line two']])
        ->and($diff['changes'])->toContain('Daily limit: 4 to 6', 'Steps added: flaky_tests', 'Repositories added: a/one', 'Threads outcome: team default to draft');
});

it('lists the versions with their author, note and diff, and restores one through the endpoints', function () {
    $this->versions->save($this->automation, ['name' => 'First'], $this->owner, 'My note');
    $this->versions->save($this->automation, ['name' => 'Second'], $this->owner);
    $oldest = $this->automation->versions()->orderBy('number')->first();

    $json = $this->actingAs($this->owner)->getJson(route('automations.versions.index', $this->automation))->assertOk()->json('versions');

    expect($json)->toHaveCount(3)->and($json[0]['number'])->toBe(3)->and($json[0]['is_current'])->toBeTrue()->and($json[0]['author'])->toBe($this->owner->name)
        ->and($json[0]['diff']['changes'])->toBe(['Name: First to Second'])->and($json[2]['diff'])->toBeNull()->and($json[1]['note'])->toBe('My note');

    $this->actingAs($this->owner)->post(route('automations.versions.restore', [$this->automation, $oldest]))->assertRedirect();

    expect($this->automation->refresh()->name)->toBe($oldest->card['name'])->and($this->automation->versions()->count())->toBe(4);

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->post(route('automations.versions.restore', [$this->automation, $oldest]))->assertForbidden();
    $other = Automation::factory()->create(['created_by_user_id' => $this->owner->id]);
    $this->actingAs($this->owner)->post(route('automations.versions.restore', [$other, $oldest]))->assertNotFound();
});

it('accepts every card field on update and refuses what is not allowed', function () {
    Repository::factory()->create(['slug' => 'acme/api']);
    Repository::factory()->create(['slug' => 'acme/web']);

    $this->actingAs($this->owner)->patch(route('automations.update', $this->automation), [
        'repository_mode' => 'list', 'repositories' => ['acme/api', 'acme/web'], 'repository_notes' => ['acme/api' => 'Mind the monolith'],
        'guardrails' => ['runs_per_day' => 50, 'open_at_once' => 2], 'start_mode' => 'by_itself', 'outcomes' => ['threads' => 'draft'],
        'steps' => [['step' => 'flaky_tests', 'settings' => ['days' => 7]]], 'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'hour'],
        'tell_user_ids' => [$this->owner->id], 'daily_limit' => 6, 'allowed_writes' => [],
    ])->assertRedirect();

    $automation = $this->automation->refresh();

    expect($automation->repositories)->toBe(['acme/api', 'acme/web'])->and($automation->guardrails)->toBe(['runs_per_day' => 48, 'open_at_once' => 2])
        ->and($automation->start_mode->value)->toBe('by_itself')->and($automation->steps)->toBe([['step' => 'flaky_tests', 'settings' => ['days' => 7]]])
        ->and($automation->daily_limit)->toBe(6)->and($automation->repository_notes)->toBe(['acme/api' => 'Mind the monolith']);

    $this->actingAs($this->owner)->patch(route('automations.update', $automation), ['repository_mode' => 'all'])->assertSessionHasErrors('repository_mode');
    $this->actingAs($this->admin)->patch(route('automations.update', $automation), ['repository_mode' => 'all'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->patch(route('automations.update', $automation), ['repositories' => ['nope/none']])->assertSessionHasErrors('repositories.0');
    $this->actingAs($this->owner)->patch(route('automations.update', $automation), ['steps' => [['step' => 'made_up']]])->assertSessionHasErrors('steps.0.step');
    $this->actingAs($this->owner)->patch(route('automations.update', $automation), ['outcomes' => ['made_up' => 'draft']])->assertSessionHasErrors('outcomes');
    $this->actingAs($this->owner)->patch(route('automations.update', $automation), ['start_mode' => 'always'])->assertSessionHasErrors('start_mode');
    $this->actingAs($this->owner)->patch(route('automations.update', $automation), ['repository_notes' => ['nope/none' => 'x']])->assertSessionHasErrors('repository_notes');
});

it('makes an automation from the fields of a card', function () {
    $this->actingAs($this->owner)->post(route('automations.store'), ['name' => 'Fresh', 'prompt' => 'Look around.', 'trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '09:00'], 'start_mode' => 'never'])->assertRedirect();

    $automation = Automation::query()->where('name', 'Fresh')->sole();

    expect($automation->is_active)->toBeFalse()->and($automation->created_by_user_id)->toBe($this->owner->id)->and($automation->start_mode->value)->toBe('never')
        ->and($automation->versions()->count())->toBeGreaterThanOrEqual(1)->and($automation->current_version_id)->not->toBeNull();

    $this->actingAs($this->owner)->post(route('automations.store'), ['trigger' => 'time'])->assertSessionHasErrors(['name', 'prompt', 'text']);
});

it('backfills version 1, the repositories and the consent', function () {
    $active = Automation::factory()->active()->create(['repository' => 'acme/api', 'created_by_user_id' => $this->owner->id]);
    $draft = Automation::factory()->create();
    $migration = require database_path('migrations/2027_01_07_000001_backfill_automation_versions.php');

    $migration->up();
    $migration->up();

    expect($active->refresh())->repositories->toBe(['acme/api'])->current_version_id->not->toBeNull()->consented_version_id->toBe($active->current_version_id)
        ->and($active->versions()->count())->toBe(1)
        ->and($draft->refresh()->consented_version_id)->toBeNull()->and($draft->current_version_id)->not->toBeNull()
        ->and(AutomationVersion::query()->where('automation_id', $this->automation->id)->count())->toBe(1);
});

it('refuses to turn on an automation that starts on events without any event to start on', function () {
    $automation = Automation::factory()->create(['created_by_user_id' => $this->owner->id, 'trigger' => 'event', 'event_trigger' => ['kinds' => [], 'batch' => 'day']]);

    expect(fn () => app(AutomationSwitch::class)->assertReady($automation, $this->owner))
        ->toThrow(ValidationException::class, 'Pick at least one thing that starts it.');
});

it('starts the clock of an active card that is saved as a check, so the check runs', function () {
    $connection = Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
    $event = Automation::factory()->active()->event()->create(['created_by_user_id' => $this->owner->id, 'claude_account_id' => ClaudeAccount::factory()->system()->create()->id]);

    $saved = $this->versions->save($event, [
        'trigger' => AutomationTrigger::Check,
        'check' => ['connectionId' => $connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 3]],
    ], $this->owner);

    expect($saved->trigger)->toBe(AutomationTrigger::Check)
        ->and($saved->fresh()->next_run_at)->not->toBeNull()
        ->and($saved->fresh()->next_run_at->lte(now()))->toBeTrue();
});

it('lets only an admin bring back a version that runs in all repositories', function () {
    $this->versions->save($this->automation, ['repository_mode' => 'all'], $this->admin);
    $everywhere = $this->automation->refresh()->currentVersion;
    $this->versions->save($this->automation, ['repository_mode' => 'list', 'repositories' => ['acme/app']], $this->admin);

    $this->actingAs($this->owner)->post(route('automations.versions.restore', [$this->automation, $everywhere]))->assertSessionHasErrors('repository_mode');

    expect($this->automation->refresh()->repository_mode->value)->toBe('list');

    $this->actingAs($this->admin)->post(route('automations.versions.restore', [$this->automation, $everywhere]))->assertSessionHasNoErrors();

    expect($this->automation->refresh()->repository_mode->value)->toBe('all');
});

it('starts a check at once when an active schedule turns into one, not at the next scheduled time', function () {
    $connection = Connection::factory()->create(['slug' => 'analytics', 'name' => 'Analytics', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);
    $this->automation->forceFill(['next_run_at' => now()->addDays(3)])->save();

    $this->versions->save($this->automation, [
        'trigger' => AutomationTrigger::Check,
        'check' => ['connectionId' => $connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 3]],
    ], $this->owner);

    expect($this->automation->fresh()->next_run_at->lte(now()))->toBeTrue();
});
