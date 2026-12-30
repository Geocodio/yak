<?php

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\DigestPreference;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Services\Automations\AutomationNotice;
use App\Services\Threads\ThreadStarter;
use App\Services\Threads\ThreadWaits;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../BuiltIns/cases.php';

it('sends each person their digest once a day', function (): void {
    builtInsAreaCases($this, [
        'holds the digest of the day in a private thread, sends it once and runs no agent turn' => [function (string $channel): void {
            Queue::fake();
            Mail::shouldReceive('raw')->never();
            DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC', 'channel' => $channel]);
            $this->mock(ThreadStarter::class)->shouldReceive('start')->never();
            $sent = [];
            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->once()->andReturnUsing(function (User $person, string $summary, ?Thread $thread, string $by) use (&$sent): void {
                $sent = [$person->id, $summary, $thread?->id, $by];
            });

            $this->artisan('automations:send-digests')->assertSuccessful();
            $this->artisan('automations:send-digests')->assertSuccessful();

            $thread = Thread::query()->sole();
            expect($sent[0])->toBe($this->person->id)
                ->and($sent[1])->toStartWith('Your automations: nothing needs you, 1 happened. ')->toContain('automations-digest/open')->toContain('signature=')
                ->and($sent[2])->toBe($thread->id)
                ->and($sent[3])->toBe($channel)
                ->and(DigestPreference::query()->sole()->last_sent_on->toDateString())->toBe(now()->toDateString())
                ->and($thread->isPrivate())->toBeTrue()
                ->and($thread->owner_user_id)->toBe($this->person->id)
                ->and($thread->isWorkspaceOnly())->toBeTrue()
                ->and(ThreadWaits::for(collect([$thread]), $this->person)[$thread->id])->toBeNull()
                ->and(ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'entry')->sole()->payload['blocks'][0]['text'])->toContain('Invites rose by a fifth')->toContain('## What happened');
            Queue::assertNothingPushed();
        }, ['email' => ['email'], 'Yak' => ['yak']]],

        'opens the digest thread for its owner only' => [function (): void {
            DigestPreference::factory()->create(['user_id' => $this->person->id]);
            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest');
            $this->artisan('automations:send-digests')->assertSuccessful();
            $thread = Thread::query()->sole();

            $this->withoutVite()->actingAs($this->person)->get(route('threads.show', $thread))->assertOk();
            $this->actingAs(User::factory()->create())->get(route('threads.show', $thread))->assertForbidden();
        }],

        'sends nothing before the time of the person, to a person who turned it off or for a quiet day' => [function (string $sendAt, bool $isEnabled, bool $hasNews): void {
            DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => $sendAt, 'timezone' => 'UTC', 'is_enabled' => $isEnabled]);

            if (! $hasNews) {
                AutomationRun::query()->delete();
            }

            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->never();

            $this->artisan('automations:send-digests')->assertSuccessful();

            expect(Thread::query()->count())->toBe(0);
        }, [
            'one minute early' => ['08:01', true, true],
            'turned off' => ['08:00', false, true],
            'a quiet day' => ['08:00', true, false],
        ]],

        'reads the time in the timezone of the person and sends again the next day' => [function (): void {
            DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => now('Europe/Paris')->format('H:i'), 'timezone' => 'Europe/Paris']);
            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->twice();

            $this->artisan('automations:send-digests')->assertSuccessful();
            // The same wall clock time the next day, also across a clock change.
            $this->travelTo(now('Europe/Paris')->addDay()->setTimezone('UTC'));
            AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
            $this->artisan('automations:send-digests')->assertSuccessful();
        }],

        'gives everybody with a say the default preference and goes on when one digest fails' => [function (): void {
            $other = User::factory()->create();
            $this->automation->update(['tell_user_ids' => [$this->person->id, $other->id]]);
            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->twice()->andThrow(new RuntimeException('down'));

            $this->artisan('automations:send-digests')->assertSuccessful();

            expect(DigestPreference::query()->pluck('user_id')->all())->toEqualCanonicalizing([$this->person->id, $other->id])
                ->and(DigestPreference::query()->first())->send_at->toBe('08:00')->channel->toBe('yak')->is_enabled->toBeTrue();
        }],
    ], function (): void {
        $this->person = User::factory()->create(['direct_messages_enabled' => false]);
        $this->automation = Automation::factory()->active()->create(['created_by_user_id' => $this->person->id, 'tell_user_ids' => [$this->person->id]]);
        AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
        $this->travelTo(now()->setTime(8, 0));
    });
});
