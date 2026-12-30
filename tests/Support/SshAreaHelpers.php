<?php

use App\Services\Threads\Contracts\SandboxManager;

/** A fresh, valid ed25519 public key line. */
function sshAreaKeyLine(string $comment = ''): string
{
    return trim('ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . random_bytes(32)) . ' ' . $comment);
}

/**
 * The commands run in sandboxes, oldest first.
 *
 * @return list<array{threadId: int, command: list<string>, stdin: ?string}>
 */
function sshAreaExecs(): array
{
    return array_values(array_map(
        fn (array $call): array => ['threadId' => $call['threadId'], 'command' => $call['arguments']['command'], 'stdin' => $call['arguments']['stdin']],
        array_filter(app(SandboxManager::class)->calls, fn (array $call): bool => $call['operation'] === 'exec'),
    ));
}

function sshAreaLastStdin(): string
{
    $execs = sshAreaExecs();

    return (string) end($execs)['stdin'];
}
