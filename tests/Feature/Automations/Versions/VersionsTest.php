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

require_once __DIR__ . '/../BuiltIns/cases.php';

function versionsAreaConsented(Automation $automation, User $owner): void
{
    app(AutomationVersions::class)->snapshot($automation, $owner);
    $automation->update(['consented_version_id' => $automation->current_version_id]);
}

function versionsAreaCheck(): array
{
    $connection = Connection::factory()->create(['slug' => 'analytics', 'tools' => [['name' => 'read_report', 'description' => '', 'inputSchema' => [], 'readOnly' => true]]]);

    return [
        'trigger' => AutomationTrigger::Check,
        'check' => ['connectionId' => $connection->id, 'tool' => 'read_report', 'arguments' => [], 'path' => 'total', 'everyMinutes' => 60, 'rule' => ['kind' => 'above', 'value' => 100, 'window' => 3]],
    ];
}

it('keeps versions of a card and asks for consent when it does more', function (): void {
    builtInsAreaCases($this, [
        'makes version 1 on the first change and one more only when the card changes' => [function (): void {
            $this->versions->save($this->automation, ['name' => 'Renamed'], $this->owner);
            $this->versions->save($this->automation, ['name' => 'Renamed', 'tell_user_ids' => []], $this->owner);
            $this->versions->save($this->automation, ['name' => '  Renamed  '], $this->owner);

            $numbers = $this->automation->versions()->orderBy('number')->get();

            expect($numbers->pluck('number')->all())->toBe([1, 2])
                ->and($numbers[1]->parent_number)->toBe(1)
                ->and($this->automation->refresh()->current_version_id)->toBe($numbers[1]->id)
                ->and($this->automation->revision())->toBe($numbers[1]->card_hash)
                ->and($this->automation->last_attended_at)->not->toBeNull();

            $this->versions->save($this->automation, ['tell_user_ids' => [2, 1]], $this->owner);
            $this->versions->save($this->automation, ['tell_user_ids' => [1, 2]], $this->owner);
            expect($this->automation->versions()->count())->toBe(3);
        }],

        'switches an automation off when somebody else loosens it, not when they tighten it' => [function (array $changes, bool $isOn): void {
            versionsAreaConsented($this->automation, $this->owner);

            $this->versions->save($this->automation, $changes, User::factory()->admin()->create());

            expect($this->automation->refresh()->is_active)->toBe($isOn)
                ->and($this->automation->next_run_at === null)->toBe(! $isOn);
        }, [
            'tighter' => [['daily_limit' => 2], true],
            'looser' => [['daily_limit' => 8], false],
        ]],

        'lets the person it acts for loosen it and keeps it on, as the new consent' => [function (): void {
            $this->versions->save($this->automation, ['daily_limit' => 20], $this->owner);

            expect($this->automation->refresh())->is_active->toBeTrue()->consented_version_id->toBe($this->automation->current_version_id);

            $this->versions->save($this->automation, ['daily_limit' => 30], User::factory()->admin()->create());
            expect($this->automation->refresh()->is_active)->toBeFalse();
        }],

        'counts a loosening against the consented version, not the one before' => [function (): void {
            $admin = User::factory()->admin()->create();
            $this->versions->save($this->automation, ['daily_limit' => 10], $this->owner);
            $this->versions->save($this->automation, ['daily_limit' => 6], $admin);
            $this->versions->save($this->automation, ['daily_limit' => 8], $admin);
            expect($this->automation->refresh()->is_active)->toBeTrue();

            $this->versions->save($this->automation, ['daily_limit' => 11], $admin);
            expect($this->automation->refresh()->is_active)->toBeFalse();
        }],

        'counts clearing the batch of the When box as loosening when the team default batches less' => [function (): void {
            app(Guardrails::class)->saveTeam(['event_batch' => 'each'], []);
            $this->automation->update(['trigger' => 'event', 'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'day']]);
            versionsAreaConsented($this->automation, $this->owner);

            $this->versions->save($this->automation, ['event_trigger' => ['kinds' => ['pull_request.merged']]], User::factory()->admin()->create());

            expect($this->automation->refresh()->is_active)->toBeFalse();
        }],

        'records the consent when somebody turns it on' => [function (): void {
            $admin = User::factory()->admin()->create();
            $this->automation->update(['is_active' => false, 'is_draft' => true]);
            $this->versions->save($this->automation, ['name' => 'Before'], $this->owner);

            $this->actingAs($admin)->post(route('automations.toggle', $this->automation), ['on' => true, 'revision' => $this->automation->refresh()->revision(), 'allowedWrites' => ['a.b']]);

            expect($this->automation->refresh())->is_active->toBeTrue()->consented_version_id->toBe($this->automation->current_version_id)->created_by_user_id->toBe($admin->id)
                ->and($this->automation->consentedVersion->card['allowed_writes'])->toBe(['a.b']);
        }],

        'clamps guardrails, drops unknown keys and keeps the note and source run' => [function (): void {
            $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id]);

            $this->versions->save($this->automation, ['guardrails' => ['runs_per_day' => 99, 'threads_per_run' => 0, 'event_batch' => 'week', 'nonsense' => 1], 'is_active' => false], $this->owner, 'From a suggestion', $run);

            expect($this->automation->refresh()->currentVersion)->note->toBe('From a suggestion')->source_run_id->toBe($run->id)
                ->and($this->automation->currentVersion->card['guardrails'])->toBe(['runs_per_day' => 48, 'threads_per_run' => 1])
                ->and($this->automation->is_active)->toBeTrue();
        }],

        'drops the call address when the trigger is no longer a call' => [function (): void {
            $automation = Automation::factory()->active()->call()->create(['created_by_user_id' => $this->owner->id]);

            $this->versions->save($automation, ['name' => 'Still a call'], $this->owner);
            expect($automation->fresh()->call_token_hash)->not->toBeNull();

            $this->versions->save($automation, ['trigger' => AutomationTrigger::Time, 'schedule' => ['every' => 'day', 'at' => '08:00']], $this->owner);
            expect($automation->fresh())->call_token_hash->toBeNull()->next_run_at->not->toBeNull();
        }],

        'keeps what the card has for a repository that the editor cannot open' => [function (): void {
            askGitHubWhoOpensRepositories();
            Repository::factory()->create(['slug' => 'acme/hidden', 'github_visibility' => 'private']);
            $this->automation->update(['is_active' => false, 'repository_mode' => 'list', 'repositories' => ['acme/hidden'], 'repository_notes' => ['acme/hidden' => 'Note'], 'guardrails' => ['repositories' => ['acme/hidden' => ['runs_per_day' => 2]]]]);

            $this->versions->save($this->automation, ['repositories' => ['acme/gone'], 'repository_notes' => [], 'guardrails' => ['open_at_once' => 2]], $this->owner);

            expect($this->automation->refresh())->repositories->toBe(['acme/gone', 'acme/hidden'])->repository_notes->toBe(['acme/hidden' => 'Note'])
                ->guardrails->toEqual(['open_at_once' => 2, 'repositories' => ['acme/hidden' => ['runs_per_day' => 2]]]);
        }],

        'moves every version to the new name of a repository' => [function (): void {
            $this->versions->save($this->automation, ['repository' => 'acme/old', 'repository_mode' => 'list', 'repositories' => ['acme/old', 'acme/web'], 'repository_notes' => ['acme/old' => 'Note'], 'guardrails' => ['repositories' => ['acme/old' => ['runs_per_day' => 2]]]], $this->owner);
            $before = $this->automation->versions()->orderByDesc('number')->first();

            $this->versions->renameRepository($this->automation, 'acme/old', 'acme/new');

            $after = $before->fresh();
            expect($after->card)->repository->toBe('acme/new')->repositories->toBe(['acme/new', 'acme/web'])->repository_notes->toBe(['acme/new' => 'Note'])
                ->and($after->card['guardrails']['repositories'])->toBe(['acme/new' => ['runs_per_day' => 2]])
                ->and($after->card_hash)->not->toBe($before->card_hash)
                ->and($after->consent_hash)->not->toBe($before->consent_hash);
        }],

        'restores an earlier version as a new one' => [function (): void {
            $this->versions->save($this->automation, ['name' => 'First'], $this->owner);
            $first = $this->automation->versions()->orderByDesc('number')->first();
            $this->versions->save($this->automation, ['name' => 'Second', 'daily_limit' => 3], $this->owner);

            $this->versions->restore($this->automation, $first, $this->owner);

            expect($this->automation->refresh())->name->toBe('First')->daily_limit->toBe(4)
                ->and($this->automation->versions()->count())->toBe(4)
                ->and($this->automation->currentVersion->note)->toBe('Restored version 2');
        }],

        'restores a version with nothing allowed as empty lists' => [function (): void {
            $this->versions->save($this->automation, ['allowed_writes' => [], 'tell_user_ids' => []], $this->owner);
            $empty = $this->automation->versions()->orderByDesc('number')->first();
            $this->versions->save($this->automation, ['allowed_writes' => ['github.add_label'], 'tell_user_ids' => [$this->owner->id]], $this->owner);

            $this->versions->restore($this->automation, $empty, $this->owner);

            expect($this->automation->refresh())->allowed_writes->toBe([])->tell_user_ids->toBe([])
                ->and($this->actingAs($this->owner)->get(route('automations.show', $this->automation))->assertOk()->inertiaProps('automation.allowedWrites'))->toBe([]);
        }],

        'lists the versions with author, note and diff, and restores one through the endpoints' => [function (): void {
            $this->versions->save($this->automation, ['name' => 'First'], $this->owner, 'My note');
            $this->versions->save($this->automation, ['name' => 'Second'], $this->owner);
            $oldest = $this->automation->versions()->orderBy('number')->first();

            $json = $this->actingAs($this->owner)->getJson(route('automations.versions.index', $this->automation))->assertOk()->json('versions');

            expect($json)->toHaveCount(3)
                ->and($json[0])->toMatchArray(['number' => 3, 'is_current' => true, 'author' => $this->owner->name])
                ->and($json[0]['diff']['changes'])->toBe(['Name: First to Second'])
                ->and($json[1])->toMatchArray(['note' => 'My note', 'is_current' => false])
                ->and($json[2]['diff'])->toBeNull();

            $this->post(route('automations.versions.restore', [$this->automation, $oldest]))->assertRedirect()->assertSessionHas('success', 'Restored version 1.');
            expect($this->automation->refresh()->name)->toBe($oldest->card['name'])->and($this->automation->versions()->count())->toBe(4);

            $other = Automation::factory()->create(['created_by_user_id' => $this->owner->id]);
            $this->post(route('automations.versions.restore', [$other, $oldest]))->assertNotFound();
            $this->actingAs(User::factory()->create())->post(route('automations.versions.restore', [$this->automation, $oldest]))->assertForbidden();
        }],

        'lets only an admin bring back a version that runs in all repositories' => [function (): void {
            $admin = User::factory()->admin()->create();
            $this->versions->save($this->automation, ['repository_mode' => 'all'], $admin);
            $everywhere = $this->automation->refresh()->currentVersion;
            $this->versions->save($this->automation, ['repository_mode' => 'list', 'repositories' => ['acme/app']], $admin);

            $this->actingAs($this->owner)->post(route('automations.versions.restore', [$this->automation, $everywhere]))->assertSessionHasErrors('repository_mode');
            expect($this->automation->refresh()->repository_mode->value)->toBe('list');

            $this->actingAs($admin)->post(route('automations.versions.restore', [$this->automation, $everywhere]))->assertSessionHasNoErrors();
            expect($this->automation->refresh()->repository_mode->value)->toBe('all');
        }],

        'accepts every card field on update and refuses what is not allowed' => [function (): void {
            Repository::factory()->create(['slug' => 'acme/api']);
            Repository::factory()->create(['slug' => 'acme/web']);
            $patch = fn (array $fields) => $this->actingAs($this->owner)->patch(route('automations.update', $this->automation), $fields);

            $patch([
                'repository_mode' => 'list', 'repositories' => ['acme/api', 'acme/web'], 'repository_notes' => ['acme/api' => 'Mind the monolith'],
                'guardrails' => ['runs_per_day' => 50, 'open_at_once' => 2], 'start_mode' => 'by_itself', 'outcomes' => ['threads' => 'draft'],
                'steps' => [['step' => 'flaky_tests', 'settings' => ['days' => 7]]], 'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'hour'],
                'tell_user_ids' => [$this->owner->id], 'daily_limit' => 6, 'allowed_writes' => [],
            ])->assertRedirect()->assertSessionHasNoErrors();

            expect($this->automation->refresh())->repositories->toBe(['acme/api', 'acme/web'])->guardrails->toBe(['runs_per_day' => 48, 'open_at_once' => 2])
                ->steps->toBe([['step' => 'flaky_tests', 'settings' => ['days' => 7]]])->daily_limit->toBe(6)->repository_notes->toBe(['acme/api' => 'Mind the monolith'])
                ->event_trigger->toEqual(['kinds' => ['pull_request.merged'], 'batch' => 'hour'])->outcomes->toBe(['threads' => 'draft'])->tell_user_ids->toBe([$this->owner->id])
                ->and($this->automation->start_mode->value)->toBe('by_itself');

            $patch(['repository_mode' => 'all'])->assertSessionHasErrors('repository_mode');
            $patch(['repositories' => ['nope/none']])->assertSessionHasErrors('repositories.0');
            $patch(['repositories' => []])->assertSessionHasErrors('repositories');
            $patch(['steps' => [['step' => 'made_up']]])->assertSessionHasErrors('steps.0.step');
            $patch(['outcomes' => ['made_up' => 'draft']])->assertSessionHasErrors('outcomes');
            $patch(['start_mode' => 'always'])->assertSessionHasErrors('start_mode');
            $patch(['repository_notes' => ['nope/none' => 'x']])->assertSessionHasErrors('repository_notes');

            $this->actingAs(User::factory()->admin()->create())->patch(route('automations.update', $this->automation), ['repository_mode' => 'all'])->assertSessionHasNoErrors();
        }],

        'makes an automation from the fields of a card' => [function (): void {
            $this->actingAs($this->owner)->post(route('automations.store'), ['name' => 'Fresh', 'prompt' => 'Look around.', 'trigger' => 'time', 'schedule' => ['every' => 'day', 'at' => '09:00'], 'start_mode' => 'never'])->assertRedirect();

            $automation = Automation::query()->where('name', 'Fresh')->sole();
            expect($automation)->is_active->toBeFalse()->created_by_user_id->toBe($this->owner->id)
                ->and($automation->start_mode->value)->toBe('never')
                ->and($automation->versions()->orderByDesc('number')->firstOrFail()->id)->toBe($automation->current_version_id);

            $this->post(route('automations.store'), ['trigger' => 'time'])->assertSessionHasErrors(['name', 'prompt', 'text']);
        }],

        'backfills version 1, the repositories and the consent, once' => [function (): void {
            $active = Automation::factory()->active()->create(['repository' => 'acme/api', 'created_by_user_id' => $this->owner->id]);
            $draft = Automation::factory()->create();
            $migration = require database_path('migrations/2027_01_07_000001_backfill_automation_versions.php');

            $migration->up();
            $migration->up();

            expect($active->refresh())->repositories->toBe(['acme/api'])->current_version_id->not->toBeNull()->consented_version_id->toBe($active->current_version_id)
                ->and($active->versions()->count())->toBe(1)
                ->and($draft->refresh())->consented_version_id->toBeNull()->current_version_id->not->toBeNull()
                ->and(AutomationVersion::query()->where('automation_id', $draft->id)->sole()->note)->toBe('Before versions');
        }],

        'refuses to turn on an automation that starts on events without any event to start on' => [function (): void {
            $automation = Automation::factory()->create(['created_by_user_id' => $this->owner->id, 'trigger' => 'event', 'event_trigger' => ['kinds' => [], 'batch' => 'day']]);

            expect(fn () => app(AutomationSwitch::class)->assertReady($automation, $this->owner))->toThrow(ValidationException::class, 'Pick at least one thing that starts it.');
        }],

        'starts the clock of an active card that is saved as a check at once' => [function (bool $isScheduled): void {
            $automation = $isScheduled ? $this->automation : Automation::factory()->active()->event()->create(['created_by_user_id' => $this->owner->id]);
            $automation->forceFill(['next_run_at' => $isScheduled ? now()->addDays(3) : null])->save();

            $saved = $this->versions->save($automation, versionsAreaCheck(), $this->owner);

            expect($saved->trigger)->toBe(AutomationTrigger::Check)
                ->and($saved->fresh()->next_run_at?->toDateTimeString())->toBe(now()->toDateTimeString());
        }, ['an event card' => [false], 'an active schedule' => [true]]],
    ], function (): void {
        Queue::fake();
        ClaudeAccount::factory()->system()->create(['is_default' => true]);
        $this->owner = User::factory()->create();
        $this->versions = app(AutomationVersions::class);
        $this->automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->owner->id, 'prompt' => "Line one\nLine two"]);
    });
});
