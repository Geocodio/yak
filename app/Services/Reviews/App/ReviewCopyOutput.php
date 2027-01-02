<?php

namespace App\Services\Reviews\App;

use App\Enums\DeploymentStatus;
use App\Models\DeploymentLog;
use App\Models\DeploymentLogChunk;
use App\Models\ReviewBuild;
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
 * @phpstan-type Step array{key: string, label: string, seconds: float|null}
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
     * The steps of the current start, and the busy one. A failed start keeps the step that it failed in. `seconds` is the
     * time that a finished step took: its commands, or the whole step when it runs none in the sandbox.
     *
     * @return array{steps: list<Step>, step: string, since: int|null}
     */
    public static function progress(ReviewCopy $copy): array
    {
        $state = $copy->review_state ?? [];
        $isWake = (bool) ($state['is_wake'] ?? false);
        $isBuilt = (bool) ($state['is_built'] ?? false);

        if (($build = self::buildOf($copy)) !== null) {
            return self::progressWithBuild($copy, $build, $isBuilt);
        }

        $logs = self::ownLogs($copy)->get(['id', 'phase', 'metadata', 'created_at']);

        $labels = ['copy' => match (true) {
            $isWake => 'Wake the sandbox',
            $isBuilt => 'Copy the built app',
            $copy instanceof ReviewBuild && $copy->status === DeploymentStatus::Pending => 'Wait for a free place',
            default => 'Copy the sandbox',
        }];
        $coldStart = (string) ($copy->preview_manifest['cold_start'] ?? '');

        if ($coldStart !== '') {
            $labels['docker'] = str_contains($coldStart, 'docker') ? 'Start Docker' : 'Start the app';
        }

        // A built app with a dataset runs them too, for the changes of the branch to its database.
        if (! $isWake && (! $isBuilt || $logs->contains('phase', 'reclaim_workspace'))) {
            $labels['branch'] = 'Get this branch';

            // A repository can also build with `.yak/preview.sh`, which only shows once it runs.
            if ((string) ($copy->preview_manifest['checkout_refresh'] ?? '') !== '' || $logs->contains('phase', 'refresh')) {
                $labels['build'] = 'Build this branch';
            }
        }

        $labels += ['probe' => 'Wait for the app to answer', ...($copy instanceof ReviewBuild ? ['save' => 'Save the build'] : ['data' => 'Set up the case'])];

        $last = $logs->last(fn (DeploymentLog $log): bool => isset(self::STEP_OF_PHASE[$log->phase ?? '']));
        $step = match ($state['step'] ?? null) {
            'data' => 'data',
            'save' => 'save',
            'copy' => 'copy',
            default => self::STEP_OF_PHASE[$last->phase ?? ''] ?? 'copy',
        };
        $ofSteps = $logs->filter(fn (DeploymentLog $log): bool => isset(self::STEP_OF_PHASE[$log->phase ?? '']))->groupBy(fn (DeploymentLog $log): string => self::STEP_OF_PHASE[$log->phase ?? '']);
        $starts = array_filter([
            'copy' => $state['started_at'] ?? null,
            ...$ofSteps->map(fn ($ofStep): ?int => $ofStep->first()?->created_at?->getTimestamp())->all(),
            ...(in_array($step, ['data', 'save'], true) ? [$step => $state['step_at'] ?? null] : []),
            // The end of a build.
            'saved' => $state['saved_at'] ?? null,
        ]);
        $ran = $ofSteps->map(fn ($ofStep): int => (int) $ofStep->sum(fn (DeploymentLog $log): int => (int) ($log->metadata['duration_ms'] ?? 0)));

        return ['steps' => self::steps($labels, [...self::between($starts), ...array_filter($ran->all())]), 'step' => $step, 'since' => $starts[$step] ?? null];
    }

    /**
     * The copy waited for a build, so its steps are the ones of the build and then its own start as one step.
     *
     * @return array{steps: list<Step>, step: string, since: int|null}
     */
    private static function progressWithBuild(ReviewCopy $copy, ReviewBuild $build, bool $isBuilt): array
    {
        $state = $copy->review_state ?? [];
        $ofBuild = self::progress($build);
        $isSettingUp = $isBuilt && ($state['step'] ?? null) === 'data';
        $opened = $isSettingUp ? self::between(['open' => (int) ($state['started_at'] ?? 0), 'data' => (int) ($state['step_at'] ?? 0)]) : [];
        $steps = [...$ofBuild['steps'], ...self::steps(['open' => 'Start your copy', 'data' => 'Set up the case'], $opened)];

        if (! $isBuilt) {
            return ['steps' => $steps, 'step' => $ofBuild['step'], 'since' => $ofBuild['since'] ?? $state['started_at'] ?? null];
        }

        return ['steps' => $steps, 'step' => $isSettingUp ? 'data' : 'open', 'since' => $state[$isSettingUp ? 'step_at' : 'started_at'] ?? null];
    }

    /**
     * The time from the start of each step to the start of the next one, for a step that runs no command in the sandbox.
     *
     * @param  array<string, int>  $starts  in the order of the steps
     * @return array<string, int>
     */
    private static function between(array $starts): array
    {
        $milliseconds = [];
        $last = null;

        foreach ($starts as $step => $start) {
            if ($last !== null) {
                $milliseconds[$last] = ($start - $starts[$last]) * 1000;
            }

            $last = $step;
        }

        return $milliseconds;
    }

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, int>  $milliseconds
     * @return list<Step>
     */
    private static function steps(array $labels, array $milliseconds): array
    {
        return array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'seconds' => isset($milliseconds[$key]) && $milliseconds[$key] > 0 ? round($milliseconds[$key] / 1000, 1) : null], array_keys($labels), array_values($labels));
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

    /** The build that the copy waited for in its current start. A wake never builds. */
    private static function buildOf(ReviewCopy $copy): ?ReviewBuild
    {
        $state = $copy->review_state ?? [];

        return ! isset($state['build']) || ($state['is_wake'] ?? false) === true ? null : ReviewBuild::query()->withoutGlobalScopes()->whereKey($state['build'])->first();
    }

    /**
     * The log of the current start, with the whole log of the build that it waited for.
     *
     * @return Builder<DeploymentLog>
     */
    private static function logs(ReviewCopy $copy): Builder
    {
        $build = self::buildOf($copy);

        return $build === null ? self::ownLogs($copy) : DeploymentLog::query()
            ->where(fn (Builder $query) => $query
                ->where('branch_deployment_id', $build->id)
                ->orWhere(fn (Builder $own) => $own->where('branch_deployment_id', $copy->id)->where('id', '>', (int) ($copy->review_state['log_from'] ?? 0))))
            ->orderBy('id');
    }

    /**
     * @return Builder<DeploymentLog>
     */
    private static function ownLogs(ReviewCopy $copy): Builder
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
