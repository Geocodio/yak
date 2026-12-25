<?php

use App\DataTransferObjects\SandboxReference;
use App\Models\Thread;

it('joins and splits a reference', function (string $server, string $joined, string $list) {
    $reference = new SandboxReference($server, 'task-55');

    expect((string) $reference)->toBe($joined)
        ->and($reference->listArguments())->toBe($list)
        ->and(SandboxReference::parse($joined))->toEqual($reference);
})->with([
    ['local', 'task-55', 'task-55'],
    ['runner-1', 'runner-1:task-55', 'runner-1: task-55'],
]);

it('counts a thread without a server as local', function (?string $host) {
    $thread = new Thread(['sandbox_host' => $host, 'sandbox_container' => 'yak-thread-5']);

    expect($thread->sandboxServer())->toBe('local')->and((string) SandboxReference::of($thread))->toBe('yak-thread-5');
})->with([null, '']);

it('names the container after the thread id when none is stored', function () {
    $thread = new Thread(['sandbox_host' => 'runner-1']);
    $thread->id = 5;

    expect((string) SandboxReference::of($thread))->toBe('runner-1:yak-thread-5');
});
