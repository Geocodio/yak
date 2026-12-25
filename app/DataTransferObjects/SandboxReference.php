<?php

namespace App\DataTransferObjects;

use App\Models\Thread;
use Stringable;

/**
 * The server and the container name of a sandbox. Its string form is what Incus takes as an instance name:
 * the bare name on the main server, "server:name" on any other.
 */
final readonly class SandboxReference implements Stringable
{
    public const string LOCAL = 'local';

    public function __construct(public string $server, public string $container) {}

    public static function of(Thread $thread): self
    {
        return new self($thread->sandboxServer(), $thread->sandbox_container ?? "yak-thread-{$thread->id}");
    }

    /** Splits at the first colon; container names never hold one. */
    public static function parse(string $value): self
    {
        if (! str_contains($value, ':')) {
            return new self(self::LOCAL, $value);
        }

        [$server, $container] = explode(':', $value, 2);

        return new self($server, $container);
    }

    public function isLocal(): bool
    {
        return $this->server === self::LOCAL;
    }

    /**
     * The argument for `incus list`. `incus list runner-1:name` succeeds with an empty answer, so a remote
     * server and its name are two arguments: `runner-1: name`.
     */
    public function listArguments(): string
    {
        return $this->isLocal() ? $this->container : "{$this->server}: {$this->container}";
    }

    public function __toString(): string
    {
        return $this->isLocal() ? $this->container : "{$this->server}:{$this->container}";
    }
}
