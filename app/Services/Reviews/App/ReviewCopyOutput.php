<?php

namespace App\Services\Reviews\App;

use App\Enums\DeploymentStatus;
use App\Models\DeploymentLog;
use App\Models\DeploymentLogChunk;
use App\Models\ReviewCopy;
use App\Services\IncusSandboxManager;
use App\Support\SecretRedactor;
use App\Support\TerminalText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Crypt;

/**
 * What the current start of a copy does and prints, read from its deployment log.
 *
 * @phpstan-type Line array{text: string, isCommand: bool}
 */
class ReviewCopyOutput
{
    /** The step that each phase of the log belongs to. */
    private const array STEP_OF_PHASE = ['cold_start' => 'docker', 'reclaim_workspace' => 'branch', 'fetch' => 'branch', 'checkout' => 'branch', 'refresh' => 'build', 'health_probe' => 'probe'];

    /** A poll reads at most this many chunks and sends at most this many lines: the last part of a long log. */
    private const int CHUNKS = 200;

    private const int LINES = 1000;

    private const int LINE_CHARACTERS = 2000;

    /** Output without a line break that is longer than this is left out: a part of it could hold half a secret. */
    private const int UNBROKEN_BYTES = 65536;

    /**
     * The steps of the current start, and the busy one. A failed start keeps the step that it failed in.
     *
     * @return array{steps: list<array{key: string, label: string}>, step: string, since: int|null}
     */
    public static function progress(ReviewCopy $copy): array
    {
        $state = $copy->review_state ?? [];
        $isWake = (bool) ($state['is_wake'] ?? false);
        $logs = self::logs($copy)->get(['id', 'phase', 'created_at']);

        $labels = ['copy' => $isWake ? 'Wake the sandbox' : 'Copy the sandbox'];
        $coldStart = (string) ($copy->preview_manifest['cold_start'] ?? '');

        if ($coldStart !== '') {
            $labels['docker'] = str_contains($coldStart, 'docker') ? 'Start Docker' : 'Start the app';
        }

        if (! $isWake) {
            $labels['branch'] = 'Get this branch';

            // A repository can also build with `.yak/preview.sh`, which only shows once it runs.
            if ((string) ($copy->preview_manifest['checkout_refresh'] ?? '') !== '' || $logs->contains('phase', 'refresh')) {
                $labels['build'] = 'Build this branch';
            }
        }

        $labels += ['probe' => 'Wait for the app to answer', 'data' => 'Set up the case'];

        $last = $logs->last(fn (DeploymentLog $log): bool => isset(self::STEP_OF_PHASE[$log->phase ?? '']));
        $step = match ($state['step'] ?? null) {
            'data' => 'data',
            'copy' => 'copy',
            default => self::STEP_OF_PHASE[$last->phase ?? ''] ?? 'copy',
        };
        $since = match ($step) {
            'data' => $state['step_at'] ?? null,
            'copy' => $state['started_at'] ?? null,
            default => $logs->first(fn (DeploymentLog $log): bool => (self::STEP_OF_PHASE[$log->phase ?? ''] ?? null) === $step)?->created_at?->getTimestamp(),
        };

        return [
            'steps' => array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys($labels), $labels),
            'step' => $step,
            'since' => $since,
        ];
    }

    /**
     * The lines after `$cursor`, without terminal codes and secrets. Only whole lines leave while a command runs, so a
     * secret that is split over two chunks is redacted as one. The cursor is sealed: one that a person wrote could start in
     * the middle of a secret.
     *
     * @return array{lines: list<Line>, cursor: string, isCut: bool}
     */
    public static function read(ReviewCopy $copy, ?string $cursor = null): array
    {
        [$copyId, $logSeen, $chunkAt, $offset, $skipIn] = array_pad((array) rescue(fn () => json_decode(Crypt::decryptString((string) $cursor), true), report: false), 5, 0);

        if ($copyId !== $copy->id) {
            [$logSeen, $chunkAt, $offset, $skipIn] = [0, 0, 0, 0];
        }

        // Rows before chunks: a row that says it is finished has all of its chunks by then.
        $logs = self::logs($copy)->get(['id', 'phase', 'message', 'metadata']);
        $chunks = DeploymentLogChunk::query()->whereIn('deployment_log_id', $logs->modelKeys())->where('id', '>=', $chunkAt)->latest('id')->limit(self::CHUNKS + 1)->get();
        // One chunk more than a poll reads says whether any was left out.
        $isCut = $chunks->count() > self::CHUNKS;
        $chunks = $chunks->take(self::CHUNKS)->reverse()->values();

        if ($isCut) {
            $logSeen = max($logSeen, (int) $chunks->first()?->deployment_log_id - 1);
        }

        $isStarting = in_array($copy->status, [DeploymentStatus::Pending, DeploymentStatus::Starting], true);
        $byLog = $chunks->groupBy('deployment_log_id');
        $lines = [];

        foreach ($logs as $log) {
            if ($log->id > $logSeen) {
                $logSeen = $log->id;

                // The command that gives the files back to their owner is a script of Yak's own.
                if ($log->phase !== 'reclaim_workspace') {
                    foreach (self::lines($log->message) as $text) {
                        $lines[] = ['text' => $text, 'isCommand' => true];
                    }
                }
            }

            $parts = [];
            $text = '';

            foreach ($byLog->get($log->id, []) as $chunk) {
                $skip = $chunk->id === $chunkAt ? $offset : 0;
                $parts[] = [$chunk->id, $skip, strlen($text)];
                $text .= substr($chunk->chunk, $skip);
            }

            if ($parts === []) {
                continue;
            }

            $start = 0;

            // The rest of a line whose start was left out can be the second half of a secret.
            if ($log->id === $skipIn || ($isCut && $log->id === $chunks->first()?->deployment_log_id)) {
                $hasBreak = preg_match('/[\r\n]/', $text, $match, PREG_OFFSET_CAPTURE) === 1;
                $start = $hasBreak ? $match[0][1] + 1 : strlen($text);
                $skipIn = $hasBreak ? 0 : $log->id;
            }

            $isDone = ! $isStarting || $log->metadata !== null || $log->id !== $logs->last()?->id;
            $break = max((int) strrpos("\n{$text}", "\n"), (int) strrpos("\r{$text}", "\r"));
            $end = $isDone ? strlen($text) : max($start, $break);

            foreach (self::lines(substr($text, $start, $end - $start)) as $line) {
                $lines[] = ['text' => $line, 'isCommand' => false];
            }

            if (strlen($text) - $end > self::UNBROKEN_BYTES) {
                $lines[] = ['text' => '[a very long line was left out]', 'isCommand' => false];
                $end = strlen($text);
                $skipIn = $log->id;
            }

            foreach ($parts as [$id, $skip, $from]) {
                if ($from <= $end) {
                    [$chunkAt, $offset] = [$id, $skip + $end - $from];
                }
            }
        }

        return ['lines' => array_slice($lines, -self::LINES), 'cursor' => Crypt::encryptString(json_encode([$copy->id, $logSeen, $chunkAt, $offset, $skipIn], JSON_THROW_ON_ERROR)), 'isCut' => $isCut || count($lines) > self::LINES];
    }

    /** Text without secrets. The sandbox holds the values of the passthrough variables, so a command can print one. */
    public static function redact(string $text): string
    {
        return SecretRedactor::redactExact($text, array_map(fn (string $name): string => (string) getenv($name), IncusSandboxManager::passthroughNames()));
    }

    /** The id of the newest log row. A new start shows only the rows after it. */
    public static function mark(ReviewCopy $copy): int
    {
        return (int) $copy->logs()->max('id');
    }

    /**
     * @return Builder<DeploymentLog>
     */
    private static function logs(ReviewCopy $copy): Builder
    {
        return DeploymentLog::query()->where('branch_deployment_id', $copy->id)->where('id', '>', (int) ($copy->review_state['log_from'] ?? 0))->orderBy('id');
    }

    /**
     * @return list<string>
     */
    private static function lines(string $text): array
    {
        $text = rtrim(self::redact(TerminalText::plain(mb_scrub($text))), "\r\n");

        return $text === '' ? [] : array_map(fn (string $line): string => mb_substr($line, 0, self::LINE_CHARACTERS), preg_split('/\r\n|\r|\n/', $text) ?: []);
    }
}
