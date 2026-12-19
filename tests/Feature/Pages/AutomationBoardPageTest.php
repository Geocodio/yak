<?php

use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AutomationBoardScenario;
use Tests\Support\SavedPage;

/*
 * The automation board in the states the server builds, as page tests open them (tests/Pages/automations).
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Queue::fake();
    $this->jane = User::factory()->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->actingAs($this->jane);
});

it('saves a board that has not run yet', function (): void {
    $automation = AutomationBoardScenario::fresh($this->jane);

    SavedPage::matches('automation-board/fresh', $this->get(route('automations.show', $automation)));
});

it('saves a board with two weeks of runs', function (): void {
    $automation = AutomationBoardScenario::fortnight($this->jane, User::factory()->create(['name' => 'Priya Shah']));

    SavedPage::matches('automation-board/fortnight', $this->get(route('automations.show', $automation)));
});

it('saves a board with a run waiting for an answer', function (): void {
    $automation = AutomationBoardScenario::waitingForAnswer($this->jane);

    SavedPage::matches('automation-board/waiting', $this->get(route('automations.show', $automation)));
});

it('saves a board that turned itself off', function (): void {
    $automation = AutomationBoardScenario::paused($this->jane);

    SavedPage::matches('automation-board/paused', $this->get(route('automations.show', $automation)));
});

it('saves the board of a built-in', function (): void {
    $automation = AutomationBoardScenario::builtIn();

    SavedPage::matches('automation-board/built-in', $this->get(route('automations.show', $automation)));
});
