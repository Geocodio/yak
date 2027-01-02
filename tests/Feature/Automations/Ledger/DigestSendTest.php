<?php

use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\DigestPreference;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Automations\AutomationDigest;
use App\Services\Automations\AutomationNotice;

require_once __DIR__ . '/../BuiltIns/cases.php';

it('sends each person who chose Slack or email their digest once a day', function (): void {
    builtInsAreaCases($this, [
        'sends it once and makes no thread' => [function (string $channel): void {
            DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC', 'channel' => $channel]);
            AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => 'failed']);
            AutomationRun::factory()->quiet()->count(2)->create(['automation_id' => $this->automation->id]);
            $sent = [];
            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->once()->andReturnUsing(function (User $person, string $text, string $by) use (&$sent): void {
                $sent = [$person->id, $text, $by];
            });

            $this->artisan('automations:send-digests')->assertSuccessful();
            $this->artisan('automations:send-digests')->assertSuccessful();

            expect($sent)->toBe([$this->person->id, implode("\n", [
                'Your automations: nothing needs you, 1 happened. ' . route('automations.index'),
                '', 'Failed runs', '- Weekly look: 1',
                '', 'Quiet runs', '- Weekly look: 2',
            ]), $channel])
                ->and(DigestPreference::query()->sole()->last_sent_on->toDateString())->toBe(now()->toDateString())
                ->and(Thread::query()->count())->toBe(0);
        }, ['email' => ['email'], 'Slack' => ['slack']]],

        'says how many things need the person' => [function (int $needs, string $words): void {
            expect(app(AutomationDigest::class)->text(['needsYou' => $needs, 'happened' => 0, 'failed' => [], 'quiet' => [], 'dropped' => []]))->toBe("Your automations: {$words}, 0 happened. " . route('automations.index'));
        }, ['one' => [1, '1 thing needs you'], 'two' => [2, '2 things need you']]],

        'sends nothing before the time, to a person who did not choose a channel or turned it off, or for a quiet day' => [function (array $preference, bool $hasNews): void {
            DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => '08:00', 'timezone' => 'UTC', 'channel' => 'email', ...$preference]);

            if (! $hasNews) {
                AutomationRun::query()->delete();
            }

            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->never();

            $this->artisan('automations:send-digests')->assertSuccessful();
        }, [
            'one minute early' => [['send_at' => '08:01'], true],
            'no channel chosen' => [['channel' => 'yak'], true],
            'turned off' => [['is_enabled' => false], true],
            'a quiet day' => [[], false],
        ]],

        'reads the time in the timezone of the person and sends again the next day' => [function (): void {
            DigestPreference::factory()->create(['user_id' => $this->person->id, 'send_at' => now('Europe/Paris')->format('H:i'), 'timezone' => 'Europe/Paris', 'channel' => 'email']);
            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->twice();

            $this->artisan('automations:send-digests')->assertSuccessful();
            // The same wall clock time the next day, also across a clock change.
            $this->travelTo(now('Europe/Paris')->addDay()->setTimezone('UTC'));
            AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
            $this->artisan('automations:send-digests')->assertSuccessful();
        }],

        'sends nothing to a person without a preference and goes on when one digest fails' => [function (): void {
            $other = User::factory()->create();
            $this->automation->update(['tell_user_ids' => [$this->person->id, $other->id, User::factory()->create()->id]]);
            DigestPreference::factory()->create(['user_id' => $this->person->id, 'channel' => 'email']);
            DigestPreference::factory()->create(['user_id' => $other->id, 'channel' => 'slack']);
            $this->mock(AutomationNotice::class)->shouldReceive('deliverDigest')->twice()->andThrow(new RuntimeException('down'));

            $this->artisan('automations:send-digests')->assertSuccessful();
        }],
    ], function (): void {
        $this->person = User::factory()->create(['direct_messages_enabled' => false]);
        $this->automation = Automation::factory()->active()->create(['name' => 'Weekly look', 'created_by_user_id' => $this->person->id, 'tell_user_ids' => [$this->person->id]]);
        AutomationRun::factory()->result()->create(['automation_id' => $this->automation->id]);
        $this->travelTo(now()->setTime(8, 0));
    });
});

it('closes the threads that held a digest, but not one that a person wrote in', function (): void {
    $threadWith = function (string $source, int $turns): Thread {
        $thread = Thread::factory()->create();
        $task = YakTask::factory()->create(['thread_id' => $thread->id, 'source' => $source]);
        TaskRun::factory()->count($turns)->sequence(fn ($sequence): array => ['attempt_number' => $sequence->index + 1])->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id]);

        return $thread;
    };
    $digest = $threadWith('automation_digest', 1);
    $answered = $threadWith('automation_digest', 2);
    $other = $threadWith('dashboard', 1);

    (require database_path('migrations/2027_02_01_000004_close_the_threads_of_automation_digests.php'))->up();

    expect($digest->refresh()->isOpen())->toBeFalse()
        ->and($digest->closed_at)->not->toBeNull()
        ->and($answered->refresh()->isOpen())->toBeTrue()
        ->and($other->refresh()->isOpen())->toBeTrue();
});
