<?php

use App\Enums\TeleportState;

it('knows which states end a teleport', function (TeleportState $state, bool $isTerminal) {
    expect($state->isTerminal())->toBe($isTerminal);
})->with([
    [TeleportState::Open, false],
    [TeleportState::WaitingForTurn, false],
    [TeleportState::Preparing, false],
    [TeleportState::Ready, false],
    [TeleportState::Completed, true],
    [TeleportState::Failed, true],
    [TeleportState::Cancelled, true],
    [TeleportState::Expired, true],
]);
