<?php

namespace App\Services\Sandboxes;

use App\DataTransferObjects\HostReading;
use App\DataTransferObjects\SandboxReference;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\CapacitySample;
use App\Models\SandboxServer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Says which sandbox servers exist and which of them answer. A runner server answers while its broker
 * keeps a fresh reading in Redis; the main server always does.
 */
class SandboxServers
{
    private const string VALID_NAME = '/^[a-z][a-z0-9-]{0,30}$/D';

    private const int REDIS_ERROR_LOG_SECONDS = 60;

    private const int PAUSE_MINUTES = 5;

    private const int ANSWER_POLL_SECONDS = 5;

    /** The sync looks each minute, so this is more than two missed looks. */
    private const int LOOK_GAP_SECONDS = 200;

    /** A runner decides what its reading holds, so a longer one is not read and not used. */
    private const int READING_MAX_BYTES = 4096;

    /** @var list<string>|null */
    private ?array $names = null;

    private int $namesExpireAt = 0;

    /** @var array<string, true> */
    private array $loggedInvalidNames = [];

    /** @var array<string, true> */
    private array $loggedMissingNetworks = [];

    private int $redisErrorLoggedAt = 0;

    /**
     * The runners that YAK_SANDBOX_SERVERS names now.
     *
     * @return list<string>
     */
    public function configured(): array
    {
        $configured = [];

        foreach (explode(',', (string) config('yak.sandbox.servers', '')) as $candidate) {
            $name = trim($candidate);

            if ($name === '') {
                continue;
            }

            if ($name === SandboxReference::LOCAL || preg_match(self::VALID_NAME, $name) !== 1) {
                $this->logInvalidName($name);

                continue;
            }

            $configured[] = $name;
        }

        return $configured;
    }

    /**
     * The address that a server gave for one of its sandboxes, once it can be one. A runner chooses what it answers, so
     * it could name the sandbox of another server: only an address in its own network counts, and never its gateway.
     *
     * @throws SandboxCommandFailed when it cannot be one, or the network of the runner is not known
     */
    public function ownAddress(string $server, string $address): string
    {
        if ($server === SandboxReference::LOCAL) {
            return $address;
        }

        [$network, $size] = $this->network($server) ?? throw new SandboxCommandFailed("The sandbox network of {$server} is not known.");
        $position = (ip2long($address) ?: 0) - $network;

        // The first address is the network, the second the gateway and the last one the broadcast address.
        if ($position < 2 || $position > $size - 2) {
            throw new SandboxCommandFailed("The sandbox server {$server} gave an address outside of its own network.");
        }

        return $address;
    }

    /**
     * Whether YAK_SANDBOX_NETWORKS lists the runner. Without it no address there can be checked, so new work goes elsewhere:
     * a new release can start before the playbook wrote that setting.
     */
    public function hasNetwork(string $server): bool
    {
        return $this->network($server) !== null;
    }

    /**
     * The first address and the size of the sandbox network that YAK_SANDBOX_NETWORKS lists for a runner.
     *
     * @return array{int, int}|null
     */
    private function network(string $server): ?array
    {
        foreach (explode(',', (string) config('yak.sandbox.networks', '')) as $entry) {
            [$name, $cidr] = [...explode('=', trim($entry), 2), ''];

            if ($name === $server && preg_match('#^([0-9.]+)/([0-9]{1,2})$#D', $cidr, $parts) === 1 && ($first = ip2long($parts[1])) !== false && $parts[2] <= 32) {
                $size = 2 ** (32 - (int) $parts[2]);

                return [$first - $first % $size, $size];
            }
        }

        if (! isset($this->loggedMissingNetworks[$server])) {
            $this->loggedMissingNetworks[$server] = true;

            Log::channel('yak')->warning('YAK_SANDBOX_NETWORKS lists no network for a sandbox server, so Yak uses no address of its sandboxes', ['server' => $server]);
        }

        return null;
    }

    /**
     * The main server first, then the configured runners, then runners that only have a row.
     * The thread driver asks every second, so the answer is kept for the reading's lifetime.
     *
     * @return list<string>
     */
    public function names(): array
    {
        if ($this->names !== null && now()->getTimestamp() < $this->namesExpireAt) {
            return $this->names;
        }

        $configured = $this->configured();

        $this->namesExpireAt = now()->getTimestamp() + $this->readingSeconds();

        try {
            $rows = array_filter(
                SandboxServer::query()->orderBy('id')->pluck('name')->all(),
                static fn (mixed $row): bool => is_string($row) && preg_match(self::VALID_NAME, $row) === 1,
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->names ??= [SandboxReference::LOCAL, ...$configured];
        }

        return $this->names = array_values(array_unique([SandboxReference::LOCAL, ...$configured, ...$rows]));
    }

    /** The row of a runner, made when the sync did not make it yet. Null for the main server and for a name that is no server. */
    public function runner(string $name): ?SandboxServer
    {
        return $name !== SandboxReference::LOCAL && in_array($name, $this->names(), true)
            ? SandboxServer::query()->firstOrCreate(['name' => $name])
            : null;
    }

    /** Null for the main server, and when the reading is missing, unusable or too old. Never cached. */
    public function reading(string $server): ?HostReading
    {
        if ($server === SandboxReference::LOCAL) {
            return null;
        }

        try {
            $json = Redis::connection('threads-commands')->getrange("broker:host@{$server}", 0, self::READING_MAX_BYTES);
        } catch (Throwable $exception) {
            $this->logRedisError($server, $exception);

            return null;
        }

        if (! is_string($json) || strlen($json) > self::READING_MAX_BYTES) {
            return null;
        }

        $reading = HostReading::fromJson($json);

        if ($reading === null || abs(now()->getTimestamp() - $reading->at) > $this->readingSeconds()) {
            return null;
        }

        return $reading;
    }

    /** Where the sync keeps the time of the last answer. */
    public static function answeredKey(string $server): string
    {
        return "sandbox-server-answered:{$server}";
    }

    /** Null when the cache holds none, or fails. */
    public function answeredAt(string $server): ?int
    {
        return $this->cachedTime(self::answeredKey($server));
    }

    public static function silentSinceKey(string $server): string
    {
        return "sandbox-server-silent-since:{$server}";
    }

    /**
     * Since when Yak itself looks and finds no answer; null while it does not. The limits after which a server is given
     * up count from here: the last answer can be long ago because Yak was away, on a server that is well.
     */
    public function silentSince(string $server): ?int
    {
        return $this->cachedTime(self::silentSinceKey($server));
    }

    /** A Redis cache gives a number back as a string. */
    private function cachedTime(string $key): ?int
    {
        $time = rescue(fn (): mixed => Cache::get($key));

        return is_numeric($time) ? (int) $time : null;
    }

    /** The sync calls it at each look without an answer. After a gap in its own looks the count starts again. */
    public function noteSilence(string $server): void
    {
        Cache::put(self::silentSinceKey($server), $this->silentSince($server) ?? now()->getTimestamp(), self::LOOK_GAP_SECONDS);
    }

    /** The sync stamps `unreachable_since` also on a server that never answered, so that says nothing. */
    public function hasEverAnswered(string $server): bool
    {
        return $this->answeredAt($server) !== null || CapacitySample::query()->where('server', $server)->exists();
    }

    public function isReachable(string $server): bool
    {
        return $server === SandboxReference::LOCAL || $this->reading($server) !== null;
    }

    /** @throws SandboxServerUnreachable */
    public function assertReachable(string $server): void
    {
        if (! $this->isReachable($server)) {
            throw SandboxServerUnreachable::named($server);
        }
    }

    /**
     * Whether a failure on the server deserves one more try: a server that just went away fails its commands while its
     * last reading still counts. By the next try it is known to be silent, so the work waits for it. True once per key
     * until {@see endSecondTry()}, and never for the main server.
     */
    public function deservesSecondTry(string $server, string $key): bool
    {
        if ($server === SandboxReference::LOCAL) {
            return false;
        }

        if (Cache::add(self::secondTryKey($key), true, now()->addDay())) {
            return true;
        }

        $this->endSecondTry($key);

        return false;
    }

    /** The work got through, or found its server silent: a later cut gives it another try. */
    public function endSecondTry(string $key): void
    {
        Cache::forget(self::secondTryKey($key));
    }

    private static function secondTryKey(string $key): string
    {
        return "sandbox-server-second-try:{$key}";
    }

    /**
     * Whether the server went away with the command that just failed. The last reading can be older than the failure, so
     * this waits, for as long as a reading counts, for a newer one or for its end. Never true for the main server.
     */
    public function wentAway(string $server): bool
    {
        $failedAt = now()->getTimestamp();

        while ($server !== SandboxReference::LOCAL) {
            $reading = $this->reading($server);

            if ($reading === null) {
                return true;
            }

            if ($reading->at > $failedAt) {
                return false;
            }

            Sleep::for(self::ANSWER_POLL_SECONDS)->seconds();
        }

        return false;
    }

    /**
     * Waits out a short gap in the readings, so finished work is not lost to it. The main server always answers.
     *
     * @throws SandboxServerUnreachable when the server stays silent for the time after which it counts as lost
     */
    public function waitForAnswer(string $server): void
    {
        $lostAt = now()->addSeconds((int) config('yak.sandbox.server_lost_seconds'));

        while (! $this->isReachable($server)) {
            if (now() >= $lostAt) {
                throw SandboxServerUnreachable::named($server);
            }

            Sleep::for(self::ANSWER_POLL_SECONDS)->seconds();
        }
    }

    /**
     * Keeps new work off a runner whose Incus did not answer in time. Its broker can still send readings,
     * so it stays reachable. The main server is never paused: there is nowhere else to go.
     */
    public function pause(string $server): void
    {
        if ($server !== SandboxReference::LOCAL) {
            Cache::put(self::pausedKey($server), true, now()->addMinutes(self::PAUSE_MINUTES));
        }
    }

    public function isPaused(string $server): bool
    {
        return $server !== SandboxReference::LOCAL && Cache::has(self::pausedKey($server));
    }

    private static function pausedKey(string $server): string
    {
        return "sandbox-server-paused:{$server}";
    }

    private function readingSeconds(): int
    {
        return (int) config('yak.sandbox.server_reading_seconds', 30);
    }

    private function logInvalidName(string $name): void
    {
        if (isset($this->loggedInvalidNames[$name])) {
            return;
        }

        $this->loggedInvalidNames[$name] = true;

        Log::channel('yak')->warning('Ignored an invalid name in YAK_SANDBOX_SERVERS', ['name' => $name]);
    }

    private function logRedisError(string $server, Throwable $exception): void
    {
        $now = now()->getTimestamp();

        if ($now - $this->redisErrorLoggedAt < self::REDIS_ERROR_LOG_SECONDS) {
            return;
        }

        $this->redisErrorLoggedAt = $now;

        Log::channel('yak')->warning('Reading the sandbox server host failed', [
            'server' => $server,
            'error' => $exception::class,
        ]);
    }
}
