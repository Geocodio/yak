<?php

use App\Enums\AutomationEffectKind;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationEvent;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\DigestPreference;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationLedger;
use App\Services\Automations\AutomationNotice;
use App\Services\Threads\ThreadStarter;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    $this->person = User::factory()->create(['email' => 'person@example.com', 'direct_messages_enabled' => false]);
    $this->automation = Automation::factory()->active()->create(['name' => 'Weekly look', 'created_by_user_id' => $this->person->id, 'tell_user_ids' => [$this->person->id]]);
    Repository::factory()->create(['slug' => 'acme/widgets', 'is_active' => true]);
});

it('builds the sections for one person', function () {
    $thread = Thread::factory()->create();
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/widgets', 'thread_id' => $thread->id]);
    AutomationRun::factory()->quiet()->count(3)->create(['automation_id' => $this->automation->id]);
    AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'asked_at' => now()]);
    AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'title' => 'Fix the flaky test']);
    AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'setting' => 'runs_per_day']);
    AutomationEvent::factory()->create(['automation_id' => $this->automation->id, 'payload' => ['dropped_reason' => 'depth']]);
    app(AutomationLedger::class)->record(AutomationRun::factory()->create(['automation_id' => $this->automation->id]), AutomationEffectKind::ThreadStarted, 'thread', 'abc', [], true);

    $content = app(AutomationDigest::class)->build($this->person, now()->subDay());
    $text = app(AutomationDigest::class)->markdown($content);

    expect($content['quiet'])->toBe(['Weekly look' => 3])
        ->and($content['dropped'])->toBe(['Weekly look' => 1])
        ->and(collect($content['needsYou'])->pluck('text')->implode('|'))->toContain('Waiting for your answer')->toContain('Fix the flaky test')->toContain('runs_per_day')
        ->and(collect($content['happened'])->pluck('text')->implode('|'))->toContain('Invites rose by a fifth')->toContain('Started a thread')
        ->and($text)->toContain('## Needs you')->toContain('## What happened')->toContain('## Quiet runs')->toContain('## Dropped events');
});

it('leaves out what the person may not read or open', function () {
    $someone = User::factory()->create();
    $private = Automation::factory()->active()->create(['created_by_user_id' => $someone->id, 'is_private' => true, 'name' => 'Private one']);
    AutomationRun::factory()->result()->create(['automation_id' => $private->id]);
    $notTold = Automation::factory()->active()->create(['created_by_user_id' => $someone->id, 'tell_user_ids' => [$someone->id], 'name' => 'Not told']);
    AutomationRun::factory()->result()->create(['automation_id' => $notTold->id]);
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'repository' => 'acme/closed']);
    $privateThread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $someone->id, 'created_by_user_id' => $someone->id]);
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'thread_id' => $privateThread->id, 'headline' => 'Seen but not linked']);

    $content = app(AutomationDigest::class)->build($this->person, now()->subDay());
    $text = app(AutomationDigest::class)->markdown($content);

    expect($text)->not->toContain('Private one')->not->toContain('Not told')->toContain('Seen but not linked')->not->toContain($privateThread->public_id)
        ->and($content['happened'])->toHaveCount(1);
});

it('is empty when nothing happened', function () {
    expect(app(AutomationDigest::class)->isEmpty(app(AutomationDigest::class)->build($this->person, now()->subDay())))->toBeTrue();
});

it('saves the preference of a person and validates it', function () {
    $this->actingAs($this->person)->put(route('settings.digest.update'), ['is_enabled' => true, 'send_at' => '07:30', 'timezone' => 'Europe/Paris', 'channel' => 'slack'])->assertRedirect();
    $this->actingAs($this->person)->put(route('settings.digest.update'), ['is_enabled' => false, 'send_at' => '09:00', 'timezone' => null, 'channel' => 'email'])->assertRedirect();

    $preference = DigestPreference::query()->where('user_id', $this->person->id)->sole();
    expect($preference->is_enabled)->toBeFalse()->and($preference->send_at)->toBe('09:00')->and($preference->channel)->toBe('email');

    $this->actingAs($this->person)->put(route('settings.digest.update'), ['is_enabled' => true, 'send_at' => '25:00', 'channel' => 'pigeon'])->assertSessionHasErrors(['send_at', 'channel']);
});

it('sends the digest once a day at the time of the person, as a thread and by the chosen channel', function () {
    $this->travelTo(now()->setTime(8, 10));
    DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC', 'channel' => 'email']);
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
    $thread = Thread::factory()->create();
    $starter = $this->mock(ThreadStarter::class);
    $starter->shouldReceive('start')->once()->withArgs(fn (...$args) => $args[0]->is($this->person) && str_contains($args[3], 'Invites rose by a fifth') && in_array(ThreadVisibility::Private, $args, true))->andReturn($thread);
    $notice = $this->mock(AutomationNotice::class);
    $notice->shouldReceive('deliverDigest')->once()->withArgs(fn (User $person, string $summary, ?Thread $sent, string $channel) => $person->is($this->person) && $sent?->is($thread) && $channel === 'email' && str_contains($summary, route('threads.show', $thread)));

    $this->artisan('automations:send-digests')->assertSuccessful();
    $this->artisan('automations:send-digests')->assertSuccessful();

    expect(DigestPreference::query()->where('user_id', $this->person->id)->value('last_sent_on')->toDateString())->toBe(now()->toDateString());
});

it('waits for the time of the person, skips a person who turned it off and sends nothing for a quiet day', function () {
    $this->travelTo(now()->setTime(7, 0));
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
    $this->mock(ThreadStarter::class)->shouldReceive('start')->never();
    $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->never();

    DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC']);
    $this->artisan('automations:send-digests')->assertSuccessful();

    $this->travelTo(now()->setTime(9, 0));
    DigestPreference::query()->update(['is_enabled' => false]);
    $this->artisan('automations:send-digests')->assertSuccessful();

    DigestPreference::query()->update(['is_enabled' => true]);
    AutomationRun::query()->delete();
    $this->artisan('automations:send-digests')->assertSuccessful();
});

it('falls back to email when no thread can start', function () {
    $this->travelTo(now()->setTime(8, 10));
    DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC', 'channel' => 'yak']);
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
    $this->mock(ThreadStarter::class)->shouldReceive('start')->andThrow(new RuntimeException('no account'));
    $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->once()->withArgs(fn (User $person, string $summary, ?Thread $thread, string $channel) => $thread === null && $channel === 'email' && str_contains($summary, 'Invites rose by a fifth'));

    $this->artisan('automations:send-digests')->assertSuccessful();
});

it('delivers a digest by email only for the email and Slack channels', function () {
    $sent = [];
    Mail::shouldReceive('raw')->twice()->andReturnUsing(function (string $text) use (&$sent): void {
        $sent[] = $text;
    });
    $notice = app(AutomationNotice::class);

    $notice->deliverDigest($this->person, 'Yak only', null, 'yak');
    $notice->deliverDigest($this->person, 'By email', null, 'email');
    $notice->deliverDigest($this->person, 'Slack falls back to email', null, 'slack');

    expect($sent)->toBe(['By email', 'Slack falls back to email']);
});
