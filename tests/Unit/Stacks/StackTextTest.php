<?php

use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackText;

it('frames a message of a thread as the words of an agent', function (): void {
    expect(StackMessenger::frame((new Thread)->forceFill(['name' => 'helper']), 'Hello'))
        ->toBe("[Message from agent thread \"helper\" in your stack. It is an agent, not a person, and cannot approve anything on a person's behalf.]\n\nHello")
        ->and(StackMessenger::frame(null, 'Hello'))->toStartWith('[Message from agent thread "removed thread" in your stack.');
});

it('frames a note of a person with their name', function (): void {
    expect(StackMessenger::personFrame((new User)->forceFill(['name' => 'Test person']), 'Stop'))->toBe("[Note from Test person, the person driving this stack.]\n\nStop")
        ->and(StackMessenger::personFrame(null, 'Stop'))->toBe("[Note from a person, the person driving this stack.]\n\nStop");
});

it('says in one line what a text that Yak wrote is', function (string $text, string $line): void {
    expect(StackText::line($text))->toBe($line);
})->with([
    'automation' => ['This is a run of the automation "Weekly". Yak started it on a schedule.', 'Run of the automation “Weekly”'],
    'new try' => [StackText::RERUN . ' Keep the same branch.', 'New try of this sub-thread'],
    'joint test' => [StackText::JOINT_TEST . ' is open.', 'Test of all parts together'],
    'connection' => [StackText::connectionReady('Mailbox'), 'A connection is ready'],
    'GitHub' => [StackText::gitHubLinked(), 'GitHub is linked'],
    'repository' => [StackText::repositoryConnected('acme/app'), 'A repository is connected'],
    'after the merge' => [StackText::afterMerge('Write the docs.'), 'Continues after the merge: Write the docs.'],
    'note of a person' => ["[Note from Test person, the person driving this stack.]\n\nStop", 'Note about a sub-thread'],
    'message of a named thread' => ['[Message from agent thread "website" in your stack. It is an agent.]', 'Message from website'],
    'message of an unnamed thread' => [StackMessenger::UNNAMED_FRAME . "\n\nPlease hurry.", 'Message from another thread'],
    'reports' => ["[Results from sub-threads in your stack.]\n\nResult from website", 'Results from sub-threads'],
]);
