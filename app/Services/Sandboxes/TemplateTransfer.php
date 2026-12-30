<?php

namespace App\Services\Sandboxes;

use App\DataTransferObjects\SandboxReference;
use App\Exceptions\BaseImageOutdated;
use App\Exceptions\SandboxCommandFailed;
use App\Models\SandboxTemplateCopy;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Runs the Incus commands that put a template copy on a server and take it away. Every command is an
 * array. The longest job (check, delete, copy, snapshot, clean-up, delete of a revoked row) stays under the
 * 900 seconds its worker gives it.
 */
class TemplateTransfer
{
    private const int CHECK_SECONDS = 15;

    private const int DELETE_SECONDS = 60;

    /** For a job that only deletes. A copy job has no room for it under its 900 seconds. */
    public const int LONG_DELETE_SECONDS = 300;

    private const int COPY_SECONDS = 660;

    private const int SNAPSHOT_SECONDS = 30;

    public const string SNAPSHOT = 'ready';

    /** A runner decides how much Incus writes back. */
    private const int ERROR_MAX_LENGTH = 10_000;

    public function __construct(private readonly SandboxServers $servers) {}

    /**
     * A copy of a snapshot is a stopped container with no snapshots, so it gets its own to start from.
     *
     * @throws Throwable after the half copied container is removed
     */
    public function copy(SandboxTemplateCopy $copy): void
    {
        $target = $this->target($copy);

        $this->checkBaseImage($copy);
        $this->remove($copy->server, $target);

        try {
            $this->run($copy->server, 'template copy', ['incus', 'copy', $copy->source, $target, '--mode=push'], self::COPY_SECONDS);
            $this->run($copy->server, 'template snapshot', ['incus', 'snapshot', 'create', $target, self::SNAPSHOT], self::SNAPSHOT_SECONDS);
        } catch (Throwable $failure) {
            // The next attempt and the delete of the row both remove what stays behind here.
            if ($this->servers->isReachable($copy->server) && ! $this->servers->isPaused($copy->server)) {
                rescue(fn () => $this->remove($copy->server, $target));
            }

            throw $failure;
        }
    }

    /**
     * The row goes only after the container is gone.
     *
     * @throws Throwable
     */
    public function delete(SandboxTemplateCopy $copy, int $seconds = self::DELETE_SECONDS): void
    {
        $this->remove($copy->server, $this->target($copy), $seconds);

        $copy->delete();
    }

    /**
     * A deploy of the app alone moves the version in the settings and leaves the image. The playbook
     * writes the real version into the image as a file.
     */
    private function checkBaseImage(SandboxTemplateCopy $copy): void
    {
        if (! str_starts_with($copy->container, TemplateCopies::BASE_CONTAINER_PREFIX)) {
            return;
        }

        $image = explode('/', $copy->source)[0];

        if (Process::timeout(self::CHECK_SECONDS)->run(['incus', 'file', 'pull', "{$image}/etc/yak/base-version-{$copy->version}", '-'])->failed()) {
            throw new BaseImageOutdated;
        }
    }

    private function target(SandboxTemplateCopy $copy): string
    {
        return (string) new SandboxReference($copy->server, $copy->container);
    }

    private function remove(string $server, string $target, int $seconds = self::DELETE_SECONDS): void
    {
        $this->run($server, 'template delete', ['incus', 'delete', $target, '--force'], $seconds, tolerate: 'Instance not found');
    }

    /**
     * A command that reaches its time limit pauses the server it works on.
     *
     * @param  list<string>  $command
     */
    private function run(string $server, string $operation, array $command, int $seconds, ?string $tolerate = null): void
    {
        try {
            $result = Process::timeout($seconds)->run($command);
        } catch (ProcessTimedOutException $exception) {
            $this->servers->pause($server);

            throw $exception;
        }

        if ($result->successful() || ($tolerate !== null && str_contains($result->errorOutput(), $tolerate))) {
            return;
        }

        $error = mb_substr(trim($result->errorOutput()), 0, self::ERROR_MAX_LENGTH);

        throw new SandboxCommandFailed("Sandbox {$operation} failed (exit {$result->exitCode()}): {$error}", (int) $result->exitCode());
    }
}
