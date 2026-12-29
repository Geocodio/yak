<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationSwitch;
use App\Services\Threads\YakToolRouter;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../Access/Scenarios.php';

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create();
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->thread = Thread::factory()->create(['owner_user_id' => $this->jane->id]);
    $this->propose = fn (string $what) => app(YakToolRouter::class)->handle($this->thread, new YakToolCall((string) Str::uuid(), 'propose_automation', ['name' => 'Old reports', 'what' => $what, 'trigger' => 'time', 'timezone' => 'UTC']));
    $this->turnOn = fn (User $person, Automation|string $automation, ?string $revision) => $this->actingAs($person)->post(route('automations.toggle', $automation), ['on' => true, 'revision' => $revision]);
});

it('acts only on the card that the person saw, and asks again whether they may', function () {
    accessAreaScenarios([
        'refuses to turn on a draft that the agent changed after the card was shown, or a page without a revision' => function (): void {
            ($this->propose)('List the old reports.');
            $seen = ThreadAutomationData::for($this->thread, $this->jane);
            ($this->propose)('Delete the old reports.');
            $refusal = ['revision' => 'This draft changed. Look at it again.'];

            ($this->turnOn)($this->jane, $seen['id'], $seen['revision'])->assertSessionHasErrors($refusal);
            ($this->turnOn)($this->jane, $seen['id'], null)->assertSessionHasErrors($refusal);
            expect(Automation::query()->sole()->is_active)->toBeFalse();

            $now = ThreadAutomationData::for($this->thread, $this->jane);
            expect($now['what'])->toBe('Delete the old reports.');
            ($this->turnOn)($this->jane, $now['id'], $now['revision'])->assertSessionHasNoErrors();
            expect(Automation::query()->sole()->is_active)->toBeTrue();
        },
        'reads the draft and writes it in one transaction, so nobody turns on what the agent changes at that moment' => function (): void {
            ($this->propose)('List the old reports.');
            $outside = DB::transactionLevel();
            $levels = [];
            DB::listen(function ($query) use (&$levels): void {
                preg_match('/^(select \* from|update) ["`]automations["`]/', $query->sql) === 1 && $levels[] = DB::transactionLevel();
            });

            ($this->propose)('Delete the old reports.');

            expect($levels)->toBe([$outside + 1, $outside + 1]);
        },
        ...accessAreaRows('refuses an old page after the card changed', [
            'another prompt, Run now' => [['prompt' => 'Delete the old reports.'], 'automations.run-now', []],
            'more allowed writes, Run now' => [['allowedWrites' => ['analytics.delete_report']], 'automations.run-now', []],
            'more allowed writes, Turn on' => [['allowedWrites' => ['analytics.delete_report']], 'automations.toggle', ['on' => true]],
        ], function (array $change, string $route, array $data): void {
            $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->jane->id, 'prompt' => 'List the old reports.']);
            $seen = $automation->refresh()->revision();
            $this->actingAs(User::factory()->admin()->create())->patch(route('automations.update', $automation), $change)->assertRedirect();
            expect($automation->refresh()->is_active)->toBeFalse();

            $this->actingAs($this->jane)->post(route($route, $automation), ['revision' => $seen, ...$data])
                ->assertSessionHasErrors(['revision' => 'This automation changed. Look at it again.']);

            expect($automation->runs()->count())->toBe(0)->and($automation->refresh()->is_active)->toBeFalse();
        }),
        ...accessAreaRows('asks again under the lock whether the person may still change it', ['automations.toggle', 'automations.run-now'], function (string $action): void {
            ($this->propose)('List the old reports.');
            $this->thread->update(['visibility' => 'team']);
            $priya = User::factory()->create();
            $seen = Automation::query()->sole();
            expect(app(AutomationAccess::class)->canChange($seen, $priya))->toBeTrue();

            // Jane turns it on for herself between the moment the page of the other person loads and their click.
            ($this->turnOn)($this->jane, $seen, $seen->revision())->assertSessionHasNoErrors();

            $this->actingAs($priya)->post(route($action, $seen), ['on' => true, 'revision' => Automation::query()->sole()->revision()])->assertForbidden();
            expect(Automation::query()->sole())->created_by_user_id->toBe($this->jane->id)->runs()->count()->toBe(0);
        }),
        ...accessAreaRows('asks again when the run starts whether the person may still run it', ['the thread becomes private', 'the owner turns it on'], function (string $takenAway): void {
            ($this->propose)('List the old reports.');
            $this->thread->update(['visibility' => 'team']);
            $priya = User::factory()->create();
            $draft = Automation::query()->sole();
            $seen = app(AutomationSwitch::class)->readyForTry($draft, $priya, $draft->revision());

            $takenAway === 'the thread becomes private'
                ? $this->thread->update(['visibility' => 'private'])
                : app(AutomationSwitch::class)->turnOn($draft, $this->jane, $draft->refresh()->revision());

            expect(fn () => app(AutomationRunner::class)->start($seen, AutomationRunReason::Manual, pressedBy: $priya))->toThrow(AuthorizationException::class)
                ->and(AutomationRun::query()->count())->toBe(0)
                ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(1);
        }),
        'leaves a draft that somebody tried to everybody in the thread' => function (): void {
            ($this->propose)('List the old reports.');
            $this->thread->update(['visibility' => 'team']);
            $sam = User::factory()->create();
            ClaudeAccount::factory()->create(['owner_user_id' => $sam->id, 'is_default' => true]);
            $seen = ThreadAutomationData::for($this->thread, $sam);

            $this->actingAs($sam)->post(route('automations.run-now', $seen['id']), ['revision' => $seen['revision']])->assertSessionHasNoErrors();

            $run = Automation::query()->sole()->runs()->sole();
            expect($run->state)->toBe(AutomationRunState::Running)
                ->and($run->thread->owner_user_id)->toBe($sam->id)
                ->and($run->thread->isPrivate())->toBeTrue()
                ->and(Automation::query()->sole())->created_by_user_id->toBeNull()->is_draft->toBeTrue()
                ->and(ThreadAutomationData::for($this->thread, $this->jane)['canTurnOn'])->toBeTrue()
                ->and(ThreadAutomationData::for($this->thread, $sam)['canTurnOn'])->toBeTrue();

            // The result of the try goes to the person who pressed the button.
            $recipients = [];
            Mail::shouldReceive('raw')->once()->andReturnUsing(function (string $text, Closure $fill) use (&$recipients): void {
                $message = Mockery::mock();
                $message->shouldReceive('to')->andReturnUsing(function (string $email) use (&$recipients, $message) {
                    $recipients[] = $email;

                    return $message;
                });
                $message->shouldReceive('subject')->andReturnSelf();
                $fill($message);
            });
            app(AutomationOutcomes::class)->finish($run, $run->thread, 'result', 'Two reports are old.');

            expect($recipients)->toBe([$sam->email]);
        },
    ], [$this->jane, $this->thread]);
});
