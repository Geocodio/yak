<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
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

beforeEach(function () {
    Queue::fake();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper']);
    $this->admin = User::factory()->admin()->create();
    ClaudeAccount::factory()->system()->create(['is_default' => true]);
    $this->thread = Thread::factory()->create(['owner_user_id' => $this->jane->id]);
    $this->propose = fn (string $what) => app(YakToolRouter::class)->handle($this->thread, new YakToolCall((string) Str::uuid(), 'propose_automation', ['name' => 'Old reports', 'what' => $what, 'trigger' => 'time', 'timezone' => 'UTC']));
    $this->turnOn = fn (User $person, Automation|string $automation, ?string $revision) => $this->actingAs($person)->post(route('automations.toggle', $automation), ['on' => true, 'revision' => $revision]);
});

it('refuses to turn on a draft that the agent changed after the card was shown', function () {
    ($this->propose)('List the old reports.');
    $seen = ThreadAutomationData::for($this->thread, $this->jane);
    ($this->propose)('Delete the old reports.');

    ($this->turnOn)($this->jane, $seen['id'], $seen['revision'])->assertSessionHasErrors(['revision' => 'This draft changed. Look at it again.']);
    expect(Automation::query()->sole()->is_active)->toBeFalse();

    $now = ThreadAutomationData::for($this->thread, $this->jane);
    expect($now['what'])->toBe('Delete the old reports.');
    ($this->turnOn)($this->jane, $now['id'], $now['revision'])->assertSessionHasNoErrors();
    expect(Automation::query()->sole()->is_active)->toBeTrue();
});

it('refuses a page that sends no revision', function () {
    ($this->propose)('List the old reports.');

    ($this->turnOn)($this->jane, Automation::query()->sole(), null)->assertSessionHasErrors(['revision' => 'This draft changed. Look at it again.']);

    expect(Automation::query()->sole()->is_active)->toBeFalse();
});

it('reads the draft and writes it in one transaction, so a person never turns on what the agent changes at that moment', function () {
    ($this->propose)('List the old reports.');
    $outside = DB::transactionLevel();
    $levels = [];
    DB::listen(function ($query) use (&$levels): void {
        preg_match('/^(select \* from|update) ["`]automations["`]/', $query->sql) === 1 && $levels[] = DB::transactionLevel();
    });

    ($this->propose)('Delete the old reports.');

    expect($levels)->toBe([$outside + 1, $outside + 1]);
});

it('refuses a try of a version that the person has not seen', function () {
    $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->jane->id, 'prompt' => 'List the old reports.']);
    $seen = $automation->refresh()->revision();
    $this->actingAs($this->admin)->patch(route('automations.update', $automation), ['prompt' => 'Delete the old reports.'])->assertRedirect();

    $this->actingAs($this->jane)->post(route('automations.run-now', $automation), ['revision' => $seen])->assertSessionHasErrors(['revision' => 'This automation changed. Look at it again.']);

    expect($automation->runs()->count())->toBe(0);
});

it('refuses an old page after the list of allowed writes changed', function (string $route, array $data) {
    $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->jane->id, 'allowed_writes' => []]);
    $seen = $automation->refresh()->revision();
    $this->actingAs($this->admin)->patch(route('automations.update', $automation), ['allowedWrites' => ['analytics.delete_report']])->assertRedirect();
    expect($automation->refresh())->allowed_writes->toBe(['analytics.delete_report'])->is_active->toBeFalse();

    $this->actingAs($this->jane)->post(route($route, $automation), ['revision' => $seen, ...$data])->assertSessionHasErrors(['revision' => 'This automation changed. Look at it again.']);

    expect($automation->runs()->count())->toBe(0)->and($automation->refresh()->is_active)->toBeFalse();
})->with([
    'Run now' => ['automations.run-now', []],
    'Turn on' => ['automations.toggle', ['on' => true]],
]);

it('asks again under the lock whether the person may still change it', function (string $action) {
    ($this->propose)('List the old reports.');
    $this->thread->update(['visibility' => 'team']);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $seen = Automation::query()->sole();
    $this->actingAs($priya);
    expect(app(AutomationAccess::class)->canChange($seen, $priya))->toBeTrue();

    // Jane turns it on for herself between the moment Priya's page loads and her click.
    ($this->turnOn)($this->jane, $seen, $seen->revision())->assertSessionHasNoErrors();

    $this->actingAs($priya)->post(route($action, $seen), ['on' => true, 'revision' => Automation::query()->sole()->revision()])->assertForbidden();
    expect(Automation::query()->sole())->created_by_user_id->toBe($this->jane->id)->runs()->count()->toBe(0);
})->with(['automations.toggle', 'automations.run-now']);

it('asks again when the run starts whether the person may still run it', function (Closure $takeAway) {
    ($this->propose)('List the old reports.');
    $this->thread->update(['visibility' => 'team']);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $seen = app(AutomationSwitch::class)->readyForTry(Automation::query()->sole(), $priya, Automation::query()->sole()->revision());

    $takeAway($this);

    expect(fn () => app(AutomationRunner::class)->start($seen, AutomationRunReason::Manual, pressedBy: $priya))->toThrow(AuthorizationException::class)
        ->and(AutomationRun::query()->count())->toBe(0)
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(1);
})->with([
    'the thread of the draft becomes private' => [fn (object $test) => $test->thread->update(['visibility' => 'private'])],
    'the owner turns it on' => [fn (object $test) => app(AutomationSwitch::class)->turnOn(Automation::query()->sole(), $test->jane, Automation::query()->sole()->revision())],
]);

it('a try of a draft leaves the draft to everybody in the thread', function () {
    ($this->propose)('List the old reports.');
    $this->thread->update(['visibility' => 'team']);
    $sam = User::factory()->create(['name' => 'Sam Lee']);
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
    Mail::fake();
    Mail::shouldReceive('raw')->once()->withArgs(function (string $text, Closure $fill) use ($sam): bool {
        $message = Mockery::mock();
        $message->shouldReceive('to')->once()->with($sam->email)->andReturnSelf();
        $message->shouldReceive('subject')->andReturnSelf();
        $fill($message);

        return true;
    });
    app(AutomationOutcomes::class)->finish($run, $run->thread, 'result', 'Two reports are old.');
});

it('lets only an admin turn on an automation that runs in all repositories', function () {
    $automation = Automation::factory()->time()->create(['repository_mode' => 'all', 'created_by_user_id' => $this->jane->id]);

    ($this->turnOn)($this->jane, $automation, $automation->revision())->assertSessionHasErrors('repository_mode');
    expect($automation->fresh()->is_active)->toBeFalse();

    ($this->turnOn)($this->admin, $automation, $automation->revision())->assertSessionHasNoErrors();
    expect($automation->fresh()->is_active)->toBeTrue();
});

it('counts turning an automation back on as attending to it', function () {
    $automation = Automation::factory()->time()->create(['created_by_user_id' => $this->jane->id, 'last_attended_at' => now()->subMonths(2)]);

    ($this->turnOn)($this->jane, $automation, $automation->revision())->assertSessionHasNoErrors();

    expect($automation->fresh()->last_attended_at->isToday())->toBeTrue();
});

it('saves the filters of events and refuses one the server cannot match', function () {
    $automation = Automation::factory()->event()->create(['created_by_user_id' => $this->jane->id]);
    $save = fn (array $filters) => $this->actingAs($this->jane)->patch(route('automations.update', $automation), ['event_trigger' => ['kinds' => ['issue.labeled'], 'batch' => 'day', 'filters' => $filters]]);

    $save(['labels' => ['bug', 'security']])->assertSessionHasNoErrors();
    expect($automation->fresh()->event_trigger['filters'])->toBe(['labels' => ['bug', 'security']]);

    $save(['colour' => ['red']])->assertSessionHasErrors('event_trigger.filters');
});

it('refuses to empty the list of a list-mode automation when only the list is sent', function () {
    Repository::factory()->create(['slug' => 'acme/app']);
    $automation = Automation::factory()->time()->create(['created_by_user_id' => $this->jane->id, 'repository_mode' => 'list', 'repositories' => ['acme/app']]);

    $this->actingAs($this->jane)->patch(route('automations.update', $automation), ['repositories' => []])->assertSessionHasErrors('repositories');
    expect($automation->fresh()->repositories)->toBe(['acme/app']);
});
