<?php

use App\Enums\AutomationEffectKind;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\DigestPreference;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationEvents;
use App\Services\Automations\AutomationLedger;
use Illuminate\Support\Facades\URL;

require_once __DIR__ . '/../BuiltIns/cases.php';

it('builds the digest of a person', function (): void {
    builtInsAreaCases($this, [
        'builds the sections for one person' => [function (): void {
            $run = ['automation_id' => $this->automation->id];
            AutomationRun::factory()->result()->create([...$run, 'repository' => 'acme/widgets', 'thread_id' => Thread::factory()->create()->id]);
            AutomationRun::factory()->result()->create([...$run, 'headline' => 'Too old', 'created_at' => now()->subDay()->subSecond()]);
            AutomationRun::factory()->quiet()->count(3)->create($run);
            AutomationRun::factory()->create([...$run, 'asked_at' => now()]);
            AutomationRun::factory()->create([...$run, 'state' => 'failed', 'headline' => 'The build broke.']);
            AutomationDraft::factory()->create([...$run, 'title' => 'Fix the flaky test']);
            AutomationSuggestion::factory()->create([...$run, 'setting' => 'runs_per_day', 'why' => 'It hit the limit.']);
            AutomationEvents::countDropped($this->automation->id, 1);
            $ledger = app(AutomationLedger::class);
            $effectRun = AutomationRun::factory()->create($run);
            $ledger->record($effectRun, AutomationEffectKind::ThreadStarted, 'thread', 'abc');
            $ledger->record($effectRun, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#1');
            $ledger->record($effectRun, AutomationEffectKind::LabelAdded, 'pull_request', 'acme/widgets#2');

            foreach ([AutomationEffectKind::MemorySaved, AutomationEffectKind::ReadingRecorded, AutomationEffectKind::SuggestionMade] as $quiet) {
                $ledger->record($effectRun, $quiet, 'note', 'x');
            }

            Automation::factory()->create(['name' => 'Paused one', 'created_by_user_id' => $this->person->id, 'is_draft' => false, 'paused_reason' => 'Two runs failed.']);
            Automation::factory()->create(['name' => 'Still a draft', 'created_by_user_id' => $this->person->id, 'paused_reason' => 'Draft reason.']);

            $content = app(AutomationDigest::class)->build($this->person, now()->subDay());

            expect($content)->toBe([
                'needsYou' => 4,
                // One result, and one for each kind of effect however often it came.
                'happened' => 3,
                'failed' => ['Weekly look' => 1],
                'quiet' => ['Weekly look' => 3],
                'dropped' => ['Weekly look' => 1],
            ])->and(app(AutomationDigest::class)->needsYouCount($this->person))->toBe(4);
        }],

        'leaves out what the person may not read or is not told about, and never what a run wrote' => [function (): void {
            $someone = User::factory()->create();
            $private = Automation::factory()->active()->create(['created_by_user_id' => $someone->id, 'is_private' => true, 'name' => 'Private one', 'tell_user_ids' => [$this->person->id]]);
            AutomationRun::factory()->result()->create(['automation_id' => $private->id]);
            $notTold = Automation::factory()->active()->create(['created_by_user_id' => $someone->id, 'tell_user_ids' => [$someone->id], 'name' => 'Not told']);
            AutomationRun::factory()->result()->create(['automation_id' => $notTold->id]);
            AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/closed']);
            AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'headline' => 'The logs held a secret.']);
            Automation::factory()->create(['created_by_user_id' => $someone->id, 'tell_user_ids' => [$someone->id], 'is_draft' => false, 'paused_reason' => 'Two runs failed.']);
            $digest = app(AutomationDigest::class);
            $content = $digest->build($this->person, now()->subDay());

            expect($content)->toBe(['needsYou' => 0, 'happened' => 1, 'failed' => [], 'quiet' => [], 'dropped' => []])
                ->and($digest->text($content))->not->toContain('secret')
                ->and($digest->needsYouCount($this->person))->toBe(0);
        }],

        'is empty when nothing happened' => [function (): void {
            $digest = app(AutomationDigest::class);

            expect($digest->isEmpty($digest->build($this->person, now()->subDay())))->toBeTrue();
        }],

        'saves the preference of a person and validates it' => [function (): void {
            $this->actingAs($this->person)->put(route('settings.digest.update'), ['is_enabled' => true, 'send_at' => '07:30', 'timezone' => 'Europe/Paris', 'channel' => 'slack'])->assertRedirect();
            $this->put(route('settings.digest.update'), ['is_enabled' => false, 'send_at' => '09:00', 'timezone' => null, 'channel' => 'email'])->assertRedirect();

            expect(DigestPreference::query()->where('user_id', $this->person->id)->sole())->is_enabled->toBeFalse()->send_at->toBe('09:00')->channel->toBe('email')->timezone->toBeNull();

            $this->put(route('settings.digest.update'), ['is_enabled' => true, 'send_at' => '25:00', 'channel' => 'yak', 'timezone' => 'Mars/Base'])->assertSessionHasErrors(['send_at', 'channel', 'timezone']);
        }],

        'opens a link that an earlier digest sent, and counts attention only for a logged-in person who lands' => [function (): void {
            $thread = Thread::factory()->create();
            $url = URL::temporarySignedRoute('automations.digest.open', now()->addDays(7), ['automation' => $this->automation->id, 'thread' => $thread->public_id]);

            $this->get($url)->assertRedirect(route('login'));
            expect($this->automation->refresh()->last_attended_at)->toBeNull();

            $this->actingAs($this->person)->get($url)->assertRedirect(route('threads.show', $thread));
            expect($this->automation->refresh()->last_attended_at)->not->toBeNull();
        }],

        'refuses a tampered or expired link and a person who may not open the target, and counts none of them' => [function (): void {
            $link = fn (array $target): string => URL::temporarySignedRoute('automations.digest.open', now()->addDays(7), $target);
            $valid = $link(['automation' => $this->automation->id]);
            $private = Thread::factory()->private($this->person)->create(['created_by_user_id' => $this->person->id]);

            $this->actingAs(User::factory()->create())->get($link(['automation' => $this->automation->id, 'thread' => $private->public_id]))->assertNotFound();
            $this->actingAs($this->person)->get($valid . '0')->assertForbidden();
            $this->get(str_replace('automation=' . $this->automation->id, 'automation=999', $valid))->assertForbidden();
            $this->travel(8)->days();
            $this->get($valid)->assertForbidden();

            expect($this->automation->refresh()->last_attended_at)->toBeNull();
        }],
    ], function (): void {
        $this->person = User::factory()->create();
        $this->automation = Automation::factory()->active()->create(['name' => 'Weekly look', 'created_by_user_id' => $this->person->id, 'tell_user_ids' => [$this->person->id]]);
        Repository::factory()->create(['slug' => 'acme/widgets']);
    });
});
