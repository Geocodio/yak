<?php

use App\DataTransferObjects\Files\SandboxUnavailable;
use App\Services\Threads\SandboxAddress;

it('reads the eth0 address of the sandbox and fails loudly without one', function () {
    $output = "4: eth0    inet 10.100.0.3/24 metric 1024 brd 10.100.0.255 scope global dynamic eth0\\       valid_lft 3541sec preferred_lft 3541sec\n";

    expect(SandboxAddress::command())->toBe('ip -4 -o addr show dev eth0')
        ->and(SandboxAddress::fromIpAddr($output))->toBe('10.100.0.3')
        ->and(fn () => SandboxAddress::fromIpAddr(''))->toThrow(RuntimeException::class, 'no IPv4 address on eth0');
});

it('gives each state its sentence, its web body and all four details', function (SandboxUnavailable $unavailable, string $message, array $webBody) {
    expect($unavailable->message())->toBe($message)
        ->and($unavailable->webBody())->toBe($webBody)
        ->and($unavailable->details())->toBe([
            'state' => $unavailable->state,
            'canRestore' => $unavailable->canRestore,
            'waitingForSlot' => $unavailable->waitingForSlot,
            'restoring' => $unavailable->restoring,
        ]);
})->with([
    'asleep' => [new SandboxUnavailable('asleep'), 'The sandbox is asleep. It wakes when someone who can drive this thread opens it.', ['state' => 'waking', 'waitingForSlot' => false, 'restoring' => false]],
    'not started' => [new SandboxUnavailable('destroyed', isNotCreated: true), 'The sandbox is not created yet.', ['state' => 'not_started', 'waitingForSlot' => false]],
    'about to be created' => [new SandboxUnavailable('destroyed', isNotCreated: true, isAboutToBeCreated: true), 'The sandbox is not created yet.', ['state' => 'not_created', 'waitingForSlot' => false]],
    'waiting to be created' => [new SandboxUnavailable('destroyed', waitingForSlot: true, isNotCreated: true), 'The sandbox is not created yet.', ['state' => 'not_created', 'waitingForSlot' => true]],
    'removed' => [new SandboxUnavailable('destroyed', canRestore: true), 'The sandbox was removed.', ['state' => 'destroyed', 'canRestore' => true]],
    'closed' => [new SandboxUnavailable('closed_destroyed'), 'This thread is closed, so its sandbox is gone.', ['state' => 'closed_destroyed']],
    'on a computer' => [new SandboxUnavailable('on_device'), 'This thread runs on a computer, so its files are there.', ['state' => 'on_device']],
    'waiting for a slot' => [new SandboxUnavailable('waking', waitingForSlot: true, restoring: true), 'The sandbox is waiting for a free slot.', ['state' => 'waking', 'waitingForSlot' => true, 'restoring' => true]],
    'restoring' => [new SandboxUnavailable('waking', restoring: true), 'The sandbox is being restored.', ['state' => 'waking', 'waitingForSlot' => false, 'restoring' => true]],
    'waking' => [new SandboxUnavailable('waking'), 'The sandbox is waking up.', ['state' => 'waking', 'waitingForSlot' => false, 'restoring' => false]],
]);
