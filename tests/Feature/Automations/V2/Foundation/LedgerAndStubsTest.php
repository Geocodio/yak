<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationEffectKind;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationCost;
use App\Services\Automations\AutomationLedger;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\Prompt\HandOffSection;
use App\Services\Automations\Prompt\MemorySection;
use App\Services\Automations\Prompt\SuggestionsSection;
use App\Services\Automations\SetupThreadGuard;
use App\Services\Automations\Tools\AutomationInventoryHandler;
use App\Services\Automations\Tools\RecordReadingHandler;
use App\Services\Automations\Tools\ScheduleFollowUpHandler;
use App\Services\Automations\Tools\StartThreadHandler;
use App\Services\Automations\Tools\SuggestChangeHandler;
use Carbon\CarbonImmutable;

it('records an effect of a run in the ledger', function () {
    $run = AutomationRun::factory()->create();

    $effect = app(AutomationLedger::class)->record($run, AutomationEffectKind::ThreadStarted, 'thread', 'abc12345', ['title' => 'Fix it'], true);

    expect($effect->automation_id)->toBe($run->automation_id)
        ->and($effect->automation_run_id)->toBe($run->id)
        ->and($effect->kind)->toBe(AutomationEffectKind::ThreadStarted)
        ->and($effect->detail)->toBe(['title' => 'Fix it'])
        ->and($effect->can_undo)->toBeTrue()
        ->and($run->effects()->count())->toBe(1);
});

it('shows cost to the person it acts for and to admins only', function () {
    $owner = User::factory()->create();
    $automation = Automation::factory()->create(['created_by_user_id' => $owner->id]);
    $cost = app(AutomationCost::class);

    expect($cost->visibleTo($owner, $automation))->toBeTrue()
        ->and($cost->visibleTo(User::factory()->create(), $automation))->toBeFalse()
        ->and($cost->visibleTo(User::factory()->admin()->create(), $automation))->toBeTrue()
        ->and($cost->forRun(AutomationRun::factory()->create()))->toBeNull()
        ->and($cost->forMonth($automation, CarbonImmutable::now()))->toBeNull();
});

it('lets the stubs do nothing safely', function () {
    $run = AutomationRun::factory()->create();
    $thread = Thread::factory()->create();

    $gate = app(AutomationStepGate::class)->run($run->automation, 'acme/widgets', false);
    expect($gate->shouldRun)->toBeTrue()->and($gate->payload)->toBeNull()->and($gate->say)->toBe('');

    foreach ([MemorySection::class, HandOffSection::class, SuggestionsSection::class] as $section) {
        expect(app($section)->render($run))->toBe('');
    }

    foreach ([StartThreadHandler::class, ScheduleFollowUpHandler::class, RecordReadingHandler::class, SuggestChangeHandler::class, AutomationInventoryHandler::class] as $handler) {
        $result = app($handler)->handle($thread, []);
        expect($result->isError)->toBeTrue()->and($result->content)->toBe('This tool is not available yet.');
    }

    expect(app(SetupThreadGuard::class)->refuse($thread, new YakToolCall('call-1', 'finish_run', [])))->toBeNull();

    $automation = app(AutomationVersions::class)->save($run->automation, ['name' => 'Renamed'], User::factory()->create());
    expect($automation->fresh()->name)->toBe('Renamed');
});
