<?php

use App\Enums\AutomationEffectKind;
use App\Enums\ThreadVisibility;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\DigestPreference;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationEvents;
use App\Services\Automations\AutomationLedger;
use App\Services\Automations\AutomationNotice;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadWaits;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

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
    AutomationEvents::countDropped($this->automation->id, 1);
    app(AutomationLedger::class)->record(AutomationRun::factory()->create(['automation_id' => $this->automation->id]), AutomationEffectKind::ThreadStarted, 'thread', 'abc', [], true);

    $content = app(AutomationDigest::class)->build($this->person, now()->subDay());
    $text = app(AutomationDigest::class)->markdown($content);

    expect($content['quiet'])->toBe(['Weekly look' => 3])
        ->and($content['dropped'])->toBe(['Weekly look' => 1])
        ->and(collect($content['needsYou'])->pluck('text')->implode('|'))->toContain('Waiting for your answer')->toContain('Fix the flaky test')->toContain('Suggests a change to runs per day')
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

    expect($text)->not->toContain('Private one')->not->toContain('Not told')->not->toContain('Seen but not linked')->toContain('in a thread you cannot open')->not->toContain($privateThread->public_id)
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

it('sends the digest once a day at the time of the person, as text and without an agent turn', function () {
    $this->travelTo(now()->setTime(8, 10));
    DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC', 'channel' => 'email']);
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
    $this->mock(ThreadStarter::class)->shouldReceive('start')->never();
    $notice = $this->mock(AutomationNotice::class);
    $notice->shouldReceive('deliverDigest')->once()->withArgs(fn (User $person, string $summary, ?Thread $thread, string $channel) => $person->is($this->person) && $thread?->isPrivate() === true && $channel === 'email' && str_contains($summary, 'automations-digest/open') && str_contains($summary, 'signature='));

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

it('keeps the digest in Yak, with no email, when the person chose Yak', function () {
    $this->travelTo(now()->setTime(8, 10));
    DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC', 'channel' => 'yak']);
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
    $this->mock(ThreadStarter::class)->shouldReceive('start')->never();
    $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->once()->withArgs(fn (User $person, string $summary, ?Thread $thread, string $channel) => $thread !== null && $channel === 'yak');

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

it('holds the digest in a private thread without any agent turn', function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->travelTo(now()->setTime(8, 10));
    DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC', 'channel' => 'yak']);
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
    $this->mock(ThreadStarter::class)->shouldReceive('start')->never();
    Mail::fake();
    Mail::shouldReceive('raw')->never();

    $this->artisan('automations:send-digests')->assertSuccessful();

    $thread = Thread::query()->sole();
    expect($thread->isPrivate())->toBeTrue()->and($thread->owner_user_id)->toBe($this->person->id)
        ->and($thread->isWorkspaceOnly())->toBeTrue()
        ->and(ThreadWaits::for(collect([$thread]), $this->person)[$thread->id])->toBeNull()
        ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'entry')->get()->pluck('payload.blocks.0.text')->implode(''))->toContain('Invites rose by a fifth')->toContain('## What happened');
    Queue::assertNothingPushed();
    $this->withoutVite()->actingAs($this->person)->get(route('threads.show', $thread))->assertOk();
    $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertForbidden();
});

it('signs the links of the digest and counts attention only for a logged-in person who lands', function () {
    $thread = Thread::factory()->create();
    AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id, 'thread_id' => $thread->id]);
    $text = app(AutomationDigest::class)->markdown(app(AutomationDigest::class)->build($this->person, now()->subDay()));
    preg_match('/\]\(([^)]+)\)/', $text, $found);
    $url = $found[1];

    expect($url)->toContain('signature=')->toContain('expires=');

    $this->get($url)->assertRedirect(route('login'));
    expect($this->automation->refresh()->last_attended_at)->toBeNull();

    $this->actingAs($this->person)->get($url)->assertRedirect(route('threads.show', $thread));
    expect($this->automation->refresh()->last_attended_at)->not->toBeNull();
});

it('refuses a tampered or expired link and does not count it', function () {
    $valid = app(AutomationDigest::class)->openUrl($this->automation, null);

    $this->actingAs($this->person)->get($valid . '0')->assertForbidden();
    $this->actingAs($this->person)->get(str_replace('automation=' . $this->automation->id, 'automation=999', $valid))->assertForbidden();
    $this->travel(8)->days();
    $this->actingAs($this->person)->get($valid)->assertForbidden();

    expect($this->automation->refresh()->last_attended_at)->toBeNull();
});

it('does not count a person who may not open the target', function () {
    $stranger = User::factory()->create();
    $private = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->person->id, 'created_by_user_id' => $this->person->id]);

    $this->actingAs($stranger)->get(app(AutomationDigest::class)->openUrl($this->automation, $private))->assertNotFound();

    expect($this->automation->refresh()->last_attended_at)->toBeNull();
});

it('keeps the drafts and suggestions of a run in a private thread out of the digest of a person who may not open it', function () {
    $someone = User::factory()->create();
    $privateThread = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $someone->id, 'created_by_user_id' => $someone->id]);
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'thread_id' => $privateThread->id]);
    AutomationDraft::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $run->id, 'title' => 'Rotate the leaked key']);
    AutomationSuggestion::factory()->create(['automation_id' => $this->automation->id, 'automation_run_id' => $run->id, 'setting' => 'runs_per_day', 'why' => 'The logs held a secret.']);

    $text = collect(app(AutomationDigest::class)->build($this->person, now()->subDay())['needsYou'])->pluck('text')->implode('|');

    expect($text)->not->toContain('Rotate the leaked key')->not->toContain('The logs held a secret.')
        ->toContain('A draft from a private thread')->toContain('from a private thread you cannot open');
});
