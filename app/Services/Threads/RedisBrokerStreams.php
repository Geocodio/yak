<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\DataTransferObjects\StreamEntry;
use App\Services\Threads\Contracts\BrokerStreams;
use Closure;
use Illuminate\Support\Facades\Redis;

class RedisBrokerStreams implements BrokerStreams
{
    private const CHANNEL_SET = 'broker:channels';

    private const GROUP = 'drivers';

    private const ATTEMPTS_KEY = 'broker:attempts';

    /** Entries another consumer left pending this long are claimed by this one. */
    public int $claimIdleMilliseconds = 60_000;

    /**
     * @param  string  $connection  a Redis connection without a key prefix: the broker uses bare names
     * @param  ?string  $commandConnection  a prefix-less connection with a read timeout, for the calls made while a request holds a lock; defaults to $connection
     * @param  ?Closure(): list<string>  $servers  the sandbox servers whose channel sets are read; null means the main server only
     */
    public function __construct(private readonly string $connection = 'threads', private readonly ?string $commandConnection = null, private readonly ?Closure $servers = null) {}

    public function register(string $channel): bool
    {
        return (int) $this->commandClient()->sAdd($this->setOf($channel), ThreadChannel::plain($channel)) === 1;
    }

    public function unregister(string $channel): void
    {
        $this->commandClient()->sRem($this->setOf($channel), ThreadChannel::plain($channel));
    }

    public function channels(string $prefix): array
    {
        $channels = [];

        foreach ($this->servers !== null ? ($this->servers)() : [SandboxReference::LOCAL] as $server) {
            foreach ((array) $this->commandClient()->sMembers($this->setOfServer($server)) as $member) {
                if (str_starts_with($member, $prefix)) {
                    $channels[] = $member . ($server === SandboxReference::LOCAL ? '' : '@' . $server);
                }
            }
        }

        sort($channels);

        return $channels;
    }

    public function command(string $channel, array $command): string
    {
        return (string) $this->commandClient()->xAdd(ThreadChannel::key($channel, 'in'), '*', ['command' => json_encode($command, JSON_THROW_ON_ERROR)]);
    }

    public function read(array $channels, string $consumer, int $blockMilliseconds, int $count): array
    {
        if ($channels === []) {
            return [];
        }

        $client = $this->client();

        foreach ($channels as $channel) {
            $client->xGroup('CREATE', ThreadChannel::key($channel, 'out'), self::GROUP, '0', true);
        }

        $this->claimAbandoned($channels, $consumer, $count);

        foreach (['0', '>'] as $position) {
            $streams = array_fill_keys(array_map(fn (string $channel): string => ThreadChannel::key($channel, 'out'), $channels), $position);
            $reply = $position === '>'
                ? $client->xReadGroup(self::GROUP, $consumer, $streams, $count, $blockMilliseconds)
                : $client->xReadGroup(self::GROUP, $consumer, $streams, $count);
            $entries = $this->entries($reply);

            if ($entries !== []) {
                return $entries;
            }
        }

        return [];
    }

    public function ack(StreamEntry $entry): void
    {
        $this->client()->xAck(ThreadChannel::key($entry->channel, 'out'), self::GROUP, [$entry->id]);
        $this->client()->hDel(self::ATTEMPTS_KEY, $this->attemptKey($entry));
    }

    public function trimBefore(string $channel, string $entryId): void
    {
        // MINID trim: the entry itself stays, because a broker of the previous release
        // reads the last entry to continue its generation and sequence after a restart.
        $this->client()->xTrim(ThreadChannel::key($channel, 'out'), $entryId, false, true);
    }

    public function delete(string $channel): void
    {
        $this->commandClient()->del(ThreadChannel::key($channel, 'in'), ThreadChannel::key($channel, 'out'), ThreadChannel::key($channel, 'dead'));
    }

    public function recordFailure(StreamEntry $entry): int
    {
        return (int) $this->client()->hIncrBy(self::ATTEMPTS_KEY, $this->attemptKey($entry), 1);
    }

    public function deadLetter(StreamEntry $entry, string $reason): void
    {
        $this->moveToDeadLetters($entry->channel, $entry->id, [
            'generation' => (string) $entry->generation,
            'sequence' => (string) $entry->sequence,
            'line' => json_encode($entry->line, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{"unencodable":true}',
            'origin' => $entry->fromBroker ? 'broker' : '',
        ], $reason);
        $this->client()->hDel(self::ATTEMPTS_KEY, $this->attemptKey($entry));
    }

    /**
     * @param  list<string>  $channels
     */
    private function claimAbandoned(array $channels, string $consumer, int $count): void
    {
        foreach ($channels as $channel) {
            try {
                $this->client()->xAutoClaim(ThreadChannel::key($channel, 'out'), self::GROUP, $consumer, $this->claimIdleMilliseconds, '0-0', $count);
            } catch (\RedisException) {
                // XAUTOCLAIM needs Redis 6.2; without it, entries stay with their consumer.
            }
        }
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function moveToDeadLetters(string $channel, string $id, array $fields, string $reason): void
    {
        $client = $this->client();
        $client->xAdd(ThreadChannel::key($channel, 'dead'), '*', ['entry_id' => $id, 'reason' => substr($reason, 0, 500), 'failed_at' => (string) time()] + $fields, 1000, true);
        $client->xAck(ThreadChannel::key($channel, 'out'), self::GROUP, [$id]);
        $client->xDel(ThreadChannel::key($channel, 'out'), [$id]);
    }

    /**
     * @param  array<array-key, mixed>  $fields
     * @return array<string, string>
     */
    private function scalarFields(array $fields): array
    {
        $scalars = [];

        foreach ($fields as $name => $value) {
            if (is_scalar($value)) {
                $scalars[(string) $name] = (string) $value;
            }
        }

        return $scalars;
    }

    private function setOf(string $channel): string
    {
        return $this->setOfServer(ThreadChannel::server($channel));
    }

    private function setOfServer(string $server): string
    {
        return $server === SandboxReference::LOCAL ? self::CHANNEL_SET : self::CHANNEL_SET . '@' . $server;
    }

    private function attemptKey(StreamEntry $entry): string
    {
        return $entry->channel . '|' . $entry->id;
    }

    /**
     * @return \Redis
     */
    private function commandClient()
    {
        return Redis::connection($this->commandConnection ?? $this->connection)->client();
    }

    /**
     * @return \Redis
     */
    private function client()
    {
        return Redis::connection($this->connection)->client();
    }

    /**
     * @return list<StreamEntry>
     */
    private function entries(mixed $reply): array
    {
        $entries = [];

        foreach (is_array($reply) ? $reply : [] as $stream => $messages) {
            $channel = ThreadChannel::fromKey((string) $stream, 'out');

            foreach ($messages as $id => $fields) {
                $line = is_string($fields['line'] ?? null) ? json_decode($fields['line'], true) : null;

                // An entry that is not a JSON object with numeric generation and sequence can never be handled.
                if (! is_array($line) || ! ctype_digit((string) ($fields['generation'] ?? '')) || ! ctype_digit((string) ($fields['sequence'] ?? ''))) {
                    $this->moveToDeadLetters($channel, (string) $id, $this->scalarFields((array) $fields), 'malformed entry');

                    continue;
                }

                $entries[] = new StreamEntry(
                    $channel,
                    (string) $id,
                    (int) $fields['generation'],
                    (int) $fields['sequence'],
                    $line,
                    ($fields['origin'] ?? null) === 'broker',
                );
            }
        }

        return $entries;
    }
}
