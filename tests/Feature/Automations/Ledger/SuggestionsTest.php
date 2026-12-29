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
use App\Services\Automations\Guardrails;
use App\Services\Automations\Prompt\SuggestionsSection;
use App\Services\Automations\Tools\SuggestChangeHandler;

require_once __DIR__ . '/../BuiltIns/cases.php';

function ledgerAreaSuggest(Thread $thread, array $input): YakToolResult
{
    return app(SuggestChangeHandler::class)->handle($thread, $input + ['why' => 'It hit the limit.']);
}

function ledgerAreaSuggestion(Automation $automation, array $attributes = []): AutomationSuggestion
{
    return AutomationSuggestion::factory()->create(['automation_id' => $automation->id, ...$attributes]);
}

it('changes an automation only when a person accepts a suggestion', function (): void {
    builtInsAreaCases($this, [
        'saves a suggestion with its secrets removed, records it in the ledger and tells the owner' => [function (): void {
            $this->notice->shouldReceive('suggestion')->once();
            $secret = 'ghp_' . str_repeat('a1B2', 9);

            $result = ledgerAreaSuggest($this->thread, ['setting' => 'runs_per_day', 'to' => '6', 'why' => "{$secret} " . str_repeat('w', 1200), 'evidence' => "Three days. {$secret}"]);

            $suggestion = AutomationSuggestion::query()->sole();
            expect($result->isError)->toBeFalse()
                ->and($suggestion)->setting->toBe('runs_per_day')->to->toBe(6)->from->toBe(4)->state->toBe(AutomationSuggestionState::Open)->automation_run_id->toBe($this->run->id)
                ->and($suggestion->why)->not->toContain($secret)
                ->and(mb_strlen($suggestion->why))->toBeLessThanOrEqual(1000)
                ->and($suggestion->evidence)->toContain('Three days.')->not->toContain($secret)
                ->and($this->automation->effects()->where('kind', AutomationEffectKind::SuggestionMade)->count())->toBe(1);
        }],

        'refuses with a sentence the run can act on' => [function (array $input, string $sentence): void {
            $this->notice->shouldReceive('suggestion')->never();

            $result = ledgerAreaSuggest($this->thread, $input);

            expect($result->isError)->toBeTrue()->and($result->content)->toContain($sentence)->and(AutomationSuggestion::query()->count())->toBe(0);
        }, [
            'no setting' => [['setting' => ' ', 'to' => '6'], 'Give the setting and the reason.'],
            'no reason' => [['setting' => 'runs_per_day', 'to' => '6', 'why' => ' '], 'Give the setting and the reason.'],
            'bad JSON' => [['setting' => 'runs_per_day', 'to' => 'six'], 'valid JSON'],
            'a value the card cannot hold' => [['setting' => 'runs_per_day', 'to' => '500'], 'most Yak allows'],
            'a repository that is not connected' => [['setting' => 'repositories', 'to' => '["acme/secret"]'], 'never grants access'],
            'a connection that does not exist' => [['setting' => 'allowed_writes', 'to' => '["nowhere.write"]'], 'added by an admin first'],
            'the same as now' => [['setting' => 'runs_per_day', 'to' => '4'], 'runs_per_day is already set to that.'],
        ]],

        'allows one open suggestion per setting' => [function (): void {
            $this->notice->shouldReceive('suggestion')->twice();

            ledgerAreaSuggest($this->thread, ['setting' => 'runs_per_day', 'to' => '6']);
            $second = ledgerAreaSuggest($this->thread, ['setting' => 'runs_per_day', 'to' => '8']);
            ledgerAreaSuggest($this->thread, ['setting' => 'threads_per_run', 'to' => '8']);

            expect($second->isError)->toBeTrue()->and($second->content)->toContain('open already')
                ->and(AutomationSuggestion::query()->count())->toBe(2);
        }],

        'does not suggest a setting again for 30 days after a dismissal' => [function (): void {
            ledgerAreaSuggestion($this->automation, ['state' => AutomationSuggestionState::Dismissed, 'dismiss_reason' => 'Too costly', 'decided_at' => now()]);
            $suggestions = app(AutomationSuggestions::class);

            $this->travelTo(now()->addDays(30)->subSecond());
            expect($suggestions->blocked($this->automation, 'runs_per_day'))->toContain('Their reason: Too costly')
                ->and($suggestions->blocked($this->automation, 'threads_per_run'))->toBeNull();

            $this->travel(1)->seconds();
            expect($suggestions->blocked($this->automation, 'runs_per_day'))->toBeNull();
        }],

        'refuses a thread that is not a run' => [function (): void {
            $result = ledgerAreaSuggest(Thread::factory()->create(), ['setting' => 'runs_per_day', 'to' => '6']);

            expect($result->isError)->toBeTrue()->and($result->content)->toContain('not a run of an automation')->and(AutomationSuggestion::query()->count())->toBe(0);
        }],

        'tells the run it may suggest, and what waits already, but not a draft that is only tried' => [function (): void {
            ledgerAreaSuggestion($this->automation, ['setting' => 'start_mode']);
            ledgerAreaSuggestion($this->automation, ['setting' => 'schedule', 'state' => AutomationSuggestionState::Accepted]);
            $section = app(SuggestionsSection::class);

            expect($section->render($this->run))->toContain('suggest_change')->toContain('runs_per_day')->toEndWith('do not suggest these again: start_mode.');

            $this->automation->update(['is_draft' => true]);
            expect($section->render($this->run->fresh()))->toBe('');
        }],

        'applies an accepted suggestion as a new version by the person who accepts, once' => [function (): void {
            $suggestion = ledgerAreaSuggestion($this->automation, ['automation_run_id' => $this->run->id, 'from' => 4, 'to' => 6, 'why' => 'It hit the limit.']);
            $accept = fn () => $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]));

            $accept()->assertRedirect();

            $version = $this->automation->refresh()->currentVersion;
            expect($suggestion->refresh())->state->toBe(AutomationSuggestionState::Accepted)->decided_by_user_id->toBe($this->owner->id)
                ->and($this->automation->daily_limit)->toBe(6)
                ->and($this->automation->last_attended_at)->not->toBeNull()
                ->and($version)->note->toBe('Accepted: It hit the limit.')->source_run_id->toBe($this->run->id)->created_by_user_id->toBe($this->owner->id);

            $accept()->assertSessionHas('error', 'Somebody answered this suggestion already.');
            $this->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]))->assertSessionHas('error', 'Somebody answered this suggestion already.');
            expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Accepted);
        }],

        'puts an accepted value where the card keeps it' => [function (): void {
            $this->automation->update(['trigger' => 'event', 'event_trigger' => ['kinds' => ['pull_request.merged'], 'batch' => 'each']]);
            $suggestions = app(AutomationSuggestions::class);

            expect($suggestions->current($this->automation->refresh(), 'event_batch'))->toBe('each');

            $suggestions->accept(ledgerAreaSuggestion($this->automation, ['setting' => 'event_batch', 'from' => 'each', 'to' => 'hour']), $this->owner);
            $suggestions->accept(ledgerAreaSuggestion($this->automation, ['setting' => 'threads_per_run', 'from' => 3, 'to' => 2]), $this->owner);

            expect($this->automation->refresh())->event_trigger->toEqual(['kinds' => ['pull_request.merged'], 'batch' => 'hour'])
                ->guardrails->toBe(['threads_per_run' => 2]);
        }],

        'lets only an admin accept a limit above the team ceiling, which raises the ceiling' => [function (): void {
            app(Guardrails::class)->saveTeam([], ['runs_per_day' => 6]);
            $suggestion = ledgerAreaSuggestion($this->automation, ['to' => 9]);

            $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertForbidden();
            expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Open);

            $this->actingAs(User::factory()->admin()->create())->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertRedirect();

            expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Accepted)
                ->and(app(Guardrails::class)->ceilings()['runs_per_day'])->toBe(9)
                ->and($this->automation->refresh()->daily_limit)->toBe(9);
        }],

        'never grants a repository that Yak does not have, and widens the mode to a list' => [function (): void {
            $suggestion = ledgerAreaSuggestion($this->automation, ['setting' => 'repositories', 'from' => ['acme/widgets'], 'to' => ['acme/widgets', 'acme/secret']]);
            Repository::factory()->create(['slug' => 'acme/widgets']);
            $accept = fn () => $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]));

            $accept()->assertStatus(422);
            expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Open);

            Repository::factory()->create(['slug' => 'acme/secret']);
            $accept()->assertRedirect();
            expect($this->automation->refresh()->repositories)->toBe(['acme/widgets', 'acme/secret'])->and($this->automation->repository_mode->value)->toBe('list');
        }],

        'narrows an all-repositories card to the one repository a suggestion names' => [function (): void {
            $this->automation->update(['repository_mode' => 'all', 'repositories' => null]);
            Repository::factory()->create(['slug' => 'acme/widgets']);
            $suggestion = ledgerAreaSuggestion($this->automation, ['setting' => 'repositories', 'from' => null, 'to' => ['acme/widgets']]);

            $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertRedirect();

            expect($this->automation->refresh()->repositories)->toBe(['acme/widgets'])->and($this->automation->repository_mode->value)->toBe('one');
        }],

        'lets only a person who may use the connection allow its write tool' => [function (): void {
            $connection = Connection::factory()->create(['slug' => 'tracker', 'access' => 'chosen']);
            $suggestion = ledgerAreaSuggestion($this->automation, ['setting' => 'allowed_writes', 'from' => [], 'to' => ['tracker.save_issue']]);
            $accept = fn () => $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]));

            $accept()->assertForbidden();

            $connection->users()->attach($this->owner->id);
            $accept()->assertRedirect();
            expect($this->automation->refresh()->allowed_writes)->toBe(['tracker.save_issue']);
        }],

        'lets only the person the automation acts for allow repositories or writes, not even an admin' => [function (string $setting, array $to): void {
            Repository::factory()->create(['slug' => 'acme/secret']);
            $suggestion = ledgerAreaSuggestion($this->automation, ['setting' => $setting, 'from' => [], 'to' => $to]);
            $admin = User::factory()->admin()->create();

            $this->actingAs($admin)->post(route('automations.suggestions.accept', [$this->automation, $suggestion]))->assertForbidden();

            expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Open)
                ->and(app(AutomationSuggestions::class)->refusalToAccept($suggestion, $admin))->toBe([403, 'Only the person this automation acts for can allow this, because its runs act in their name.']);
        }, ['repositories' => ['repositories', ['acme/secret']], 'writes' => ['allowed_writes', ['tracker.save_issue']]]],

        'dismisses with a reason that becomes the next version of the memory, when it fits' => [function (string $memory, bool $isAdded): void {
            AutomationMemoryVersion::factory()->content($memory)->create(['automation_id' => $this->automation->id, 'repository' => 'acme/widgets', 'number' => 3]);
            $suggestion = ledgerAreaSuggestion($this->automation, ['automation_run_id' => $this->run->id]);

            $this->actingAs($this->owner)->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]), ['reason' => 'Costs too much'])->assertRedirect();

            $last = AutomationMemoryVersion::query()->where('automation_id', $this->automation->id)->orderByDesc('number')->first();
            expect($suggestion->refresh())->state->toBe(AutomationSuggestionState::Dismissed)->dismiss_reason->toBe('Costs too much')
                ->and($last->number)->toBe($isAdded ? 4 : 3)
                ->and($last->content)->toStartWith($memory);

            if ($isAdded) {
                expect($last->content)->toContain('Their reason: Costs too much')
                    ->and($last->sha256)->toBe(hash('sha256', $last->content))
                    ->and($last->created_by_user_id)->toBe($this->owner->id);
            }
        }, [
            'a short memory' => ['Known: the weekly report is late on Mondays.', true],
            'a full memory' => ['# Start' . str_repeat('x', 7990), false],
        ]],

        'dismisses without a reason and writes nothing to memory' => [function (): void {
            $suggestion = ledgerAreaSuggestion($this->automation);

            $this->actingAs($this->owner)->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]), ['reason' => str_repeat('r', 1001)])->assertSessionHasErrors('reason');
            $this->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]))->assertRedirect();

            expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Dismissed)->and(AutomationMemoryVersion::query()->count())->toBe(0);
        }],

        'keeps out people who may not change the automation, and suggestions of other automations' => [function (): void {
            $suggestion = ledgerAreaSuggestion($this->automation);
            $foreign = AutomationSuggestion::factory()->create();

            $this->actingAs(User::factory()->create())->post(route('automations.suggestions.dismiss', [$this->automation, $suggestion]))->assertForbidden();
            $this->actingAs($this->owner)->post(route('automations.suggestions.accept', [$this->automation, $foreign]))->assertNotFound();
            $this->post(route('automations.suggestions.dismiss', [$this->automation, $foreign]))->assertNotFound();

            expect($suggestion->refresh()->state)->toBe(AutomationSuggestionState::Open)->and($foreign->refresh()->state)->toBe(AutomationSuggestionState::Open);
        }],
    ], function (): void {
        // An active automation must stay ready to run when a suggestion changes it, so it needs an account.
        ClaudeAccount::factory()->system()->create(['is_default' => true]);
        $this->owner = User::factory()->create();
        $this->automation = Automation::factory()->active()->create(['created_by_user_id' => $this->owner->id, 'tell_user_ids' => [$this->owner->id], 'repositories' => ['acme/widgets']]);
        $this->run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/widgets']);
        $this->thread = Thread::factory()->create(['automation_run_id' => $this->run->id]);
        $this->notice = $this->mock(AutomationNotice::class);
    });
});
