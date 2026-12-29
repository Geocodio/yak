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

require_once __DIR__ . '/../BuiltIns/cases.php';

/**
 * @return array{needsYou: string, happened: list<string>}
 */
function ledgerAreaTexts(array $content): array
{
    return ['needsYou' => implode('|', array_column($content['needsYou'], 'text')), 'happened' => array_column($content['happened'], 'text')];
}

it('builds the digest of a person and signs its links', function (): void {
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
            $texts = ledgerAreaTexts($content);

            expect($content['quiet'])->toBe(['Weekly look' => 3])
                ->and($content['dropped'])->toBe(['Weekly look' => 1])
                ->and($texts['needsYou'])->toBe('Waiting for your answer.|Draft waiting: Fix the flaky test|Suggests a change to runs per day: It hit the limit.|Paused. Two runs failed.|A run failed. The build broke.')
                ->and($texts['happened'])->toEqualCanonicalizing(['Invites rose by a fifth', 'Started a thread', 'Added a label (2 times)'])
                // Each line names its automation and links to it.
                ->and(array_column($content['needsYou'], 'url'))->toHaveCount(5)
                ->and(array_column($content['happened'], 'url'))->toHaveCount(3)
                ->and(array_column($content['happened'], 'automation'))->toBe(['Weekly look', 'Weekly look', 'Weekly look']);
        }],

        'leaves out what the person may not read or is not told about, and hides a thread they cannot open' => [function (): void {
            $someone = User::factory()->create();
            $private = Automation::factory()->active()->create(['created_by_user_id' => $someone->id, 'is_private' => true, 'name' => 'Private one', 'tell_user_ids' => [$this->person->id]]);
            AutomationRun::factory()->result()->create(['automation_id' => $private->id]);
            $notTold = Automation::factory()->active()->create(['created_by_user_id' => $someone->id, 'tell_user_ids' => [$someone->id], 'name' => 'Not told']);
            AutomationRun::factory()->result()->create(['automation_id' => $notTold->id]);
            AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/closed']);
            $hidden = Thread::factory()->private($someone)->create(['created_by_user_id' => $someone->id]);
            $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'thread_id' => $hidden->id]);
            AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'thread_id' => $hidden->id, 'headline' => 'Seen but not linked']);
            AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $run->id, 'title' => 'Rotate the leaked key']);
            AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $run->id, 'setting' => 'runs_per_day', 'why' => 'The logs held a secret.']);

            $digest = app(AutomationDigest::class);
            $content = $digest->build($this->person, now()->subDay());
            $text = $digest->markdown($content);

            expect($text)->not->toContain('Private one')->not->toContain('Not told')->not->toContain('Seen but not linked')->not->toContain($hidden->public_id)
                ->not->toContain('Rotate the leaked key')->not->toContain('The logs held a secret.')
                ->toContain('A draft from a private thread')->toContain('from a private thread you cannot open')
                ->and(ledgerAreaTexts($content)['happened'])->toBe(['It found something, in a thread you cannot open.']);
        }],

        'is empty when nothing happened' => [function (): void {
            $digest = app(AutomationDigest::class);

            expect($digest->isEmpty($digest->build($this->person, now()->subDay())))->toBeTrue();
        }],

        'saves the preference of a person and validates it' => [function (): void {
            $this->actingAs($this->person)->put(route('settings.digest.update'), ['is_enabled' => true, 'send_at' => '07:30', 'timezone' => 'Europe/Paris', 'channel' => 'slack'])->assertRedirect();
            $this->put(route('settings.digest.update'), ['is_enabled' => false, 'send_at' => '09:00', 'timezone' => null, 'channel' => 'email'])->assertRedirect();

            expect(DigestPreference::query()->where('user_id', $this->person->id)->sole())->is_enabled->toBeFalse()->send_at->toBe('09:00')->channel->toBe('email')->timezone->toBeNull();

            $this->put(route('settings.digest.update'), ['is_enabled' => true, 'send_at' => '25:00', 'channel' => 'pigeon', 'timezone' => 'Mars/Base'])->assertSessionHasErrors(['send_at', 'channel', 'timezone']);
        }],

        'signs the links for a week and counts attention only for a logged-in person who lands' => [function (): void {
            $thread = Thread::factory()->create();
            AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'thread_id' => $thread->id]);
            $digest = app(AutomationDigest::class);
            preg_match('/\]\(([^)]+)\)/', $digest->markdown($digest->build($this->person, now()->subDay())), $found);
            $url = $found[1];

            expect($url)->toContain('signature=')->toContain('expires=' . now()->addDays(7)->getTimestamp());

            $this->get($url)->assertRedirect(route('login'));
            expect($this->automation->refresh()->last_attended_at)->toBeNull();

            $this->actingAs($this->person)->get($url)->assertRedirect(route('threads.show', $thread));
            expect($this->automation->refresh()->last_attended_at)->not->toBeNull();
        }],

        'refuses a tampered or expired link and a person who may not open the target, and counts none of them' => [function (): void {
            $digest = app(AutomationDigest::class);
            $valid = $digest->openUrl($this->automation, null);
            $private = Thread::factory()->private($this->person)->create(['created_by_user_id' => $this->person->id]);

            $this->actingAs(User::factory()->create())->get($digest->openUrl($this->automation, $private))->assertNotFound();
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
