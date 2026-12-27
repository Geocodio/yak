<?php

namespace App\Services\Ask;

use App\Models\AskSession;
use App\Services\IncusSandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use App\Services\Threads\RunnerDelivery;
use App\Services\Threads\SandboxAddress;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * The small container that is always on and runs the Claude of every conversation. It holds no secret of Yak. Claude has
 * no file and no command tool in it, and each session runs as its own system user, so no session reads another one.
 *
 * A live runner is never swapped, and this container always has one. So its name carries the version of the runner: a
 * new version gets a new container, and the old one goes when its last session ended.
 */
class AskRoom
{
    public const string PREFIX = 'yak-ask-room-';

    /** Holds the home of each session. */
    private const string HOMES = '/ask';

    /** Copy, start and unpacking the runner, on a slow host. */
    private const int LOCK_SECONDS = 600;

    public function __construct(private readonly IncusSandboxManager $sandboxes, private readonly IncusThreadSandboxManager $incus, private readonly RunnerDelivery $runnerDelivery) {}

    /** Makes the room when it is not there and returns its name. */
    public function ensure(): string
    {
        $room = self::name();

        Cache::lock('ask:room', self::LOCK_SECONDS)->block(120, function () use ($room): void {
            $state = $this->states()[$room] ?? null;

            // A worker can be killed while it makes the room, and such a room can still have the runner of the template.
            if ($state === 'RUNNING' && trim($this->asRoot($room, 'test -d ' . self::HOMES . ' || echo unfinished')) !== 'unfinished') {
                return;
            }

            // A stopped room has no live session, so a fresh copy is as good as a start.
            if ($state !== null) {
                $this->incus->deleteContainer($room);
            }

            $this->incus->warm($this->sandboxes->resolveBaseSource(), $room, isLimited: true);

            try {
                Process::timeout(30)->run(['incus', 'config', 'set', $room, 'limits.memory=' . config('yak.ask.room_memory')])->throw();

                if (! $this->runnerDelivery->deliverToNew($room)) {
                    throw new RuntimeException('The room of Ask Yak did not get the runner of this version');
                }

                // Last, because it marks the room as finished.
                $this->asRoot($room, 'install -d -m 711 ' . self::HOMES);
            } catch (\Throwable $exception) {
                $this->incus->deleteContainer($room);

                throw $exception;
            }
        });

        return $room;
    }

    public function address(string $room): string
    {
        return SandboxAddress::fromIpAddr($this->asRoot($room, SandboxAddress::command()));
    }

    /** Makes the system user of a session and a home that only this user can open. */
    public function admit(AskSession $session): void
    {
        $userId = $session->systemUserId();
        $home = $session->homeDirectory();

        $this->asRoot($session->room, $this->removalScript($session) . "\nset -e\ngroupadd --gid {$userId} ask{$userId}\n"
            . "useradd --uid {$userId} --gid {$userId} --no-create-home --home-dir {$home} --shell /usr/sbin/nologin ask{$userId}\n"
            . "install -d -m 700 -o {$userId} -g {$userId} {$home} {$home}/.claude");
    }

    /** Ends everything that runs as the session's user and deletes the user and its files. */
    public function dismiss(AskSession $session): void
    {
        if (isset($this->states()[$session->room])) {
            $this->asRoot($session->room, $this->removalScript($session));
        }
    }

    /** Deletes rooms of earlier versions that no session uses. Returns how many went. */
    public function deleteOld(): int
    {
        $rooms = array_keys($this->states());
        $used = AskSession::query()->live()->whereIn('room', $rooms)->pluck('room')->all();
        $old = array_diff($rooms, $used, config('yak.ask.enabled') ? [self::name()] : []);
        array_walk($old, fn (string $room) => $this->incus->deleteContainer($room));

        return count($old);
    }

    public static function name(): string
    {
        $directory = (string) config('yak.sandbox.runner_bundle_path');
        $versions = array_map(fn (string $part): string => is_file("{$directory}/{$part}.version") ? trim((string) file_get_contents("{$directory}/{$part}.version")) : '', ['deps', 'src']);

        return self::PREFIX . substr(hash('sha256', implode(':', [...$versions, config('yak.sandbox.base_version'), config('yak.sandbox.base_extras_hash')])), 0, 10);
    }

    /**
     * @return array<string, string> the state of each room on the host, by name
     */
    private function states(): array
    {
        $output = Process::timeout(30)->run(['incus', 'list', self::PREFIX, '--format', 'csv', '-c', 'n,s'])->throw()->output();
        $states = [];

        foreach (array_filter(explode("\n", trim($output))) as $line) {
            [$name, $state] = [...explode(',', $line), ''];
            $states[trim($name)] = trim($state);
        }

        return array_filter($states, fn (string $name): bool => str_starts_with($name, self::PREFIX), ARRAY_FILTER_USE_KEY);
    }

    private function removalScript(AskSession $session): string
    {
        $userId = $session->systemUserId();

        return "pkill -KILL -u {$userId} || true\nuserdel ask{$userId} 2>/dev/null || true\ngroupdel ask{$userId} 2>/dev/null || true\nrm -rf {$session->homeDirectory()}";
    }

    /**
     * @throws ProcessTimedOutException
     */
    private function asRoot(string $room, string $script): string
    {
        return $this->sandboxes->run($room, $script, timeout: 30, asRoot: true)->throw()->output();
    }
}
