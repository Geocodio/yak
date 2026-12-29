<?php

use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationNotice;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

it('tells the right people right away', function () {
    $creator = User::factory()->create(['email' => 'creator@example.com', 'direct_messages_enabled' => false]);
    $teammate = User::factory()->create(['email' => 'teammate@example.com', 'direct_messages_enabled' => false]);
    $automation = Automation::factory()->active()->create(['name' => 'Weekly look', 'created_by_user_id' => $creator->id, 'tell_user_ids' => []]);
    $told = Automation::factory()->active()->create(['name' => 'Told', 'created_by_user_id' => $creator->id, 'tell_user_ids' => [$teammate->id]]);
    $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'acts_for_user_id' => $creator->id]);
    $notice = app(AutomationNotice::class);
    $sent = [];
    Mail::shouldReceive('raw')->andReturnUsing(function (string $text, Closure $callback) use (&$sent): void {
        $message = new class
        {
            public ?string $to = null;

            public function to(string $address): static
            {
                $this->to = $address;

                return $this;
            }

            public function subject(string $subject): static
            {
                return $this;
            }
        };
        $callback($message);
        $sent[$message->to][] = $text;
    });

    $notice->questionAsked($run, Thread::factory()->create(), 'Which repository first?');
    $notice->draftWaiting($told, AutomationDraft::factory()->create(['automation_id' => $told->id, 'title' => 'Fix the flaky test']));
    $notice->suggestion($automation, AutomationSuggestion::factory()->create(['automation_id' => $automation->id]));
    $notice->paused($automation, 'Two runs failed in a row.');
    $notice->failed($run, 'The sandbox did not start.');
    $notice->finishedItself($run, 'The migration is done.');

    expect($sent['creator@example.com'])->toHaveCount(5)
        ->and($sent['creator@example.com'][0])->toContain('Weekly look has a question: Which repository first?')
        ->and($sent['creator@example.com'][1])->toContain('suggests a change to runs_per_day')
        ->and($sent['creator@example.com'][2])->toBe('Weekly look paused. Two runs failed in a row.')
        ->and($sent['creator@example.com'][3])->toContain('failed. The sandbox did not start.')
        ->and($sent['creator@example.com'][4])->toBe('Weekly look finished itself. The migration is done.')
        ->and($sent['teammate@example.com'])->toBe(['Told has a draft waiting: Fix the flaky test']);
});

it('shows the text of a private thread in an email', function () {
    $person = User::factory()->create(['direct_messages_enabled' => false]);
    $automation = Automation::factory()->active()->create(['name' => 'Weekly look', 'created_by_user_id' => $person->id, 'tell_user_ids' => []]);
    $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'acts_for_user_id' => $person->id]);
    Mail::shouldReceive('raw')->once()->withArgs(fn (string $text): bool => $text === 'Weekly look has a question: Which repository first?');

    app(AutomationNotice::class)->questionAsked($run, Thread::factory()->private($person)->create(), 'Which repository first?');
});

it('shows the text of a thread that read a sensitive connection in a Slack direct message, not in an email', function () {
    config()->set('yak.channels.slack.bot_token', 'xoxb-test');
    Http::fake(['slack.com/*' => Http::response(['ok' => true])]);
    $onSlack = User::factory()->create(['slack_user_id' => 'U123', 'direct_messages_enabled' => true]);
    $onEmail = User::factory()->create(['direct_messages_enabled' => false]);
    $notice = app(AutomationNotice::class);
    Mail::shouldReceive('raw')->once()->withArgs(fn (string $text): bool => $text === 'An automation has something for you. Open Yak to read it.');

    foreach ([$onSlack, $onEmail] as $person) {
        $automation = Automation::factory()->active()->create(['name' => 'Weekly look', 'created_by_user_id' => $person->id, 'tell_user_ids' => []]);
        $run = AutomationRun::factory()->create(['automation_id' => $automation->id, 'acts_for_user_id' => $person->id]);
        $notice->questionAsked($run, readsSensitiveConnection(Thread::factory()->private($person)->create()), 'Which repository first?');
    }

    Http::assertSent(fn (Request $request): bool => $request['channel'] === 'U123' && $request['text'] === 'Weekly look has a question: Which repository first?');
});
