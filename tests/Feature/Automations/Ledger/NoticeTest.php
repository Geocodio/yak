<?php

use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationNotice;
use App\Services\Push\ThreadPush;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

require_once __DIR__ . '/../BuiltIns/cases.php';

/**
 * Collects the emails by address, as `[text, subject]`.
 *
 * @param  array<string, list<array{0: string, 1: string}>>  $sent
 */
function ledgerAreaCaptureMail(array &$sent): void
{
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text, Closure $callback) use (&$sent): void {
        $message = new class
        {
            public string $to = '';

            public string $subject = '';

            public function to(string $address): static
            {
                $this->to = $address;

                return $this;
            }

            public function subject(string $subject): static
            {
                $this->subject = $subject;

                return $this;
            }
        };
        $callback($message);
        $sent[$message->to][] = [$text, $message->subject];
    });
}

it('tells the right people about an automation', function (): void {
    builtInsAreaCases($this, [
        'tells the right people right away' => [function (): void {
            $creator = User::factory()->create(['email' => 'creator@example.com', 'direct_messages_enabled' => false]);
            $teammate = User::factory()->create(['email' => 'teammate@example.com', 'direct_messages_enabled' => false]);
            $automation = Automation::factory()->active()->create(['name' => 'Weekly look', 'created_by_user_id' => $creator->id, 'tell_user_ids' => []]);
            $told = Automation::factory()->active()->create(['name' => 'Told', 'created_by_user_id' => $creator->id, 'tell_user_ids' => [$teammate->id]]);
            $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'acts_for_user_id' => $creator->id]);
            $sent = [];
            ledgerAreaCaptureMail($sent);
            $notice = app(AutomationNotice::class);

            $notice->questionAsked($run, Thread::factory()->create(), '  ' . str_repeat('q', 141));
            $notice->draftWaiting($told, AutomationDraft::factory()->create(['automation_id' => $told->id, 'title' => 'Fix the flaky test']));
            $notice->suggestion($automation, AutomationSuggestion::factory()->create(['automation_id' => $automation->id, 'why' => 'It hit the limit.']));
            $notice->paused($automation, 'Two runs failed in a row.');
            $notice->failed($run, 'The sandbox did not start.');
            $notice->finishedItself($run, ' The migration is done. ');
            $notice->finishedItself($run);
            $notice->tellResult($run, Thread::factory()->create(), 'Found three.');
            $notice->tellCreator($automation, 'It needs you.');
            $notice->tellUser($teammate, $automation, 'You too.');

            expect(array_column($sent['creator@example.com'], 0))->toBe([
                'Weekly look has a question: ' . str_repeat('q', 140) . '...',
                'Weekly look suggests a change to runs_per_day: It hit the limit.',
                'Weekly look paused. Two runs failed in a row.',
                'Weekly look failed. The sandbox did not start.',
                'Weekly look finished itself. The migration is done.',
                'Weekly look finished itself.',
                'Weekly look: Found three.',
                'Weekly look: It needs you.',
            ])
                ->and(array_column($sent['teammate@example.com'], 0))->toBe(['Told has a draft waiting: Fix the flaky test', 'Weekly look: You too.'])
                ->and($sent['creator@example.com'][0][1])->toBe('Yak automation');
        }],

        'shows the text of a private thread, keeps that of sensitive data out of email, and tells nobody who may not open it' => [function (): void {
            config()->set('yak.channels.slack.bot_token', 'xoxb-test');
            Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
            $onSlack = User::factory()->create(['slack_user_id' => 'U123', 'direct_messages_enabled' => true]);
            $onEmail = User::factory()->create(['direct_messages_enabled' => false]);
            $this->mock(ThreadPush::class)->shouldReceive('send')->times(3);
            $emails = [];
            Mail::shouldReceive('raw')->twice()->andReturnUsing(function (string $text) use (&$emails): void {
                $emails[] = $text;
            });
            $notice = app(AutomationNotice::class);
            $ask = function (User $person, Thread $thread) use ($notice): void {
                $automation = Automation::factory()->active()->create(['name' => 'Weekly look', 'created_by_user_id' => $person->id, 'tell_user_ids' => []]);
                $notice->questionAsked(AutomationRun::factory()->create(['automation_id' => $automation->id, 'acts_for_user_id' => $person->id]), $thread, 'Which repository first?');
            };

            $ask($onSlack, readsSensitiveConnection(Thread::factory()->private($onSlack)->create()));
            $ask($onEmail, Thread::factory()->private($onEmail)->create());
            $ask($onEmail, readsSensitiveConnection(Thread::factory()->private($onEmail)->create()));
            $ask($onEmail, Thread::factory()->private($onSlack)->create());

            expect($emails)->toBe(['Weekly look has a question: Which repository first?', 'An automation has something for you. Open Yak to read it.']);
            Http::assertSentCount(1);
            Http::assertSent(fn (Request $request): bool => $request['channel'] === 'U123' && $request['text'] === 'Weekly look has a question: Which repository first?');
        }],

        'sends the name of an automation to Slack as plain text' => [function (): void {
            config()->set('yak.channels.slack.bot_token', 'xoxb-test');
            Http::fake(['slack.com/*' => Http::response(['ok' => true])]);

            app(AutomationNotice::class)->deliverDigest(User::factory()->create(['slack_user_id' => 'U123', 'direct_messages_enabled' => true]), '- <!channel> & co: 1', 'slack');

            Http::assertSent(fn (Request $request): bool => $request['text'] === '- &lt;!channel&gt; &amp; co: 1');
        }],

        'delivers a digest by email for the email channel and for Slack without a direct message' => [function (): void {
            $person = User::factory()->create(['direct_messages_enabled' => false]);
            $sent = [];
            ledgerAreaCaptureMail($sent);
            $notice = app(AutomationNotice::class);

            $notice->deliverDigest($person, 'By email', 'email');
            $notice->deliverDigest($person, 'Slack falls back to email', 'slack');

            expect(array_column($sent[$person->email], 0))->toBe(['By email', 'Slack falls back to email']);
        }],

        'does not fail when a message cannot be sent' => [function (): void {
            Mail::shouldReceive('raw')->once()->andThrow(new RuntimeException('down'));

            app(AutomationNotice::class)->deliverDigest(User::factory()->create(['direct_messages_enabled' => false]), 'By email', 'email');
        }],
    ]);
});
