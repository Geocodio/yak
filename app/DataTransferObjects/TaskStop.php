<?php

namespace App\DataTransferObjects;

use App\Enums\StopKind;
use App\Services\Threads\SandboxMemory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

final readonly class TaskStop
{
    private const string CI_NEVER_REPORTED = "CI on Yak's change didn't report back";

    private const string CI_STILL_FAILING = "Yak's change still fails CI";

    /** How the summaries of a CI stop began before they said "CI". Stops stored then keep that text. */
    private const array FORMER_CI_SUMMARIES = [
        "The automated checks on Yak's change didn't report back",
        "Yak's change still fails the automated checks",
        'The default branch kept failing the same checks',
    ];

    /** The error a CI retry ends on when it changed nothing and GitHub would not run the failed checks again. */
    private const string CI_RERUN_REFUSED = 'Retry made no changes to the branch, so CI could not run again on it.';

    public function __construct(
        public StopKind $kind,
        public string $summary,
        public string $detail,
        public ?string $ask = null,
        public bool $canContinueAsIs = false,
        public ?CarbonImmutable $resetsAt = null,
    ) {}

    /** A person pressed Stop and left it there. Yak waits for them and starts nothing by itself. */
    public static function byPerson(string $name): self
    {
        return new self(StopKind::NeedsYou, "{$name} stopped this request.", "{$name} stopped the turn.", 'Send a message to go on.');
    }

    public static function refreshingWorkspace(string $repositorySlug, string $detail): self
    {
        return new self(
            StopKind::YakRetrying,
            "Yak's workspace for {$repositorySlug} needed a refresh after an update, so this is paused while that runs.",
            $detail,
        );
    }

    public static function setupFailed(string $repositorySlug, string $detail): self
    {
        return new self(
            StopKind::YakStopped,
            "Yak couldn't get its workspace for {$repositorySlug} ready, so it stopped before starting.",
            $detail,
        );
    }

    public static function ciNeverReported(int $minutes, string $detail): self
    {
        return new self(
            StopKind::YakStopped,
            self::CI_NEVER_REPORTED . " within {$minutes} minutes, so Yak stopped waiting.",
            $detail,
        );
    }

    private const string WAITED_ON_DEFAULT_BRANCH = 'The default branch kept failing the same CI';

    /**
     * @param  list<string>  $checks
     */
    public static function waitedOnDefaultBranch(int $hours, array $checks): self
    {
        return new self(
            StopKind::YakStopped,
            self::WAITED_ON_DEFAULT_BRANCH . ", so Yak stopped waiting after {$hours} hours (" . implode(', ', $checks) . ').',
            'Yak was waiting for the default branch to pass ' . implode(', ', $checks) . ' before updating this branch.',
        );
    }

    private const string WAITED_ON_FIX = 'The fix in another thread did not merge';

    /**
     * @param  list<string>  $checks
     */
    public static function waitedOnFix(int $hours, array $checks): self
    {
        return new self(
            StopKind::YakStopped,
            self::WAITED_ON_FIX . ", so Yak stopped waiting after {$hours} hours (" . implode(', ', $checks) . ').',
            'Yak was waiting for another thread to fix ' . implode(', ', $checks) . ' before updating this branch.',
        );
    }

    /**
     * @param  list<string>  $failingChecks
     */
    public static function ciStillFailing(int $attempts, array $failingChecks, string $detail): self
    {
        $failing = $failingChecks === [] ? '' : ' (failing: ' . implode(', ', $failingChecks) . ')';

        return new self(
            StopKind::YakStopped,
            self::CI_STILL_FAILING . " after {$attempts} tries{$failing}.",
            $detail,
        );
    }

    /**
     * Whether a recorded stop came from CI: checks that kept failing, never reported, or could not run again.
     */
    public static function isCiStop(?string $summary, ?string $detail): bool
    {
        return Str::startsWith((string) $summary, self::FORMER_CI_SUMMARIES)
            || str_starts_with((string) $summary, self::CI_STILL_FAILING)
            || str_starts_with((string) $summary, self::CI_NEVER_REPORTED)
            || str_starts_with((string) $summary, self::WAITED_ON_DEFAULT_BRANCH)
            || str_starts_with((string) $summary, self::WAITED_ON_FIX)
            || str_starts_with((string) $detail, self::CI_RERUN_REFUSED);
    }

    public static function yakSideProblem(string $detail): self
    {
        return new self(
            StopKind::YakStopped,
            'Yak ran into a problem on its side and stopped before finishing.',
            $detail,
        );
    }

    /**
     * Yak's Claude account could not run the work: it hit its usage limit, or Claude rejected it.
     *
     * @param  ?CarbonImmutable  $resetsAt  when the usage limit lifts, when Claude said so
     */
    public static function claudeAccountUnavailable(bool $rejected, string $detail, ?CarbonImmutable $resetsAt = null): self
    {
        $resets = $resetsAt === null ? '' : ' The limit resets at ' . self::resetText($resetsAt) . '.';

        return new self(
            StopKind::YakStopped,
            $rejected
                ? self::REJECTED . ', so Yak stopped before finishing.'
                : self::USAGE_LIMIT . ", so Yak stopped before finishing.{$resets}",
            $detail,
            resetsAt: $rejected ? null : $resetsAt,
        );
    }

    /** "13:00 UTC", with the day when the reset is more than a day away. */
    public static function resetText(CarbonImmutable $resetsAt): string
    {
        return $resetsAt->utc()->format($resetsAt->gt(now()->addDay()) ? 'H:i \U\T\C \o\n j F Y' : 'H:i \U\T\C');
    }

    private const string REJECTED = "Claude rejected Yak's account";

    private const string USAGE_LIMIT = "Yak's Claude account hit its usage limit";

    /**
     * Whether a stop came from the Claude account's usage limit. Yak never starts such work again by itself, so a
     * reset does not set off every stopped task at once and use the limit up again.
     */
    public static function isUsageLimitStop(TaskStop $stop): bool
    {
        return str_starts_with($stop->summary, self::USAGE_LIMIT);
    }

    /** Whether the Claude account stopped the work: its usage limit, or a secret Claude rejects. */
    public static function isAccountStop(self $stop): bool
    {
        return self::isUsageLimitStop($stop) || str_starts_with($stop->summary, self::REJECTED);
    }

    /** The level to log a failed task at: a usage limit is a condition of the shared Claude account, not a fault to report. */
    public static function failureLogLevel(?TaskStop $stop): string
    {
        return $stop !== null && self::isUsageLimitStop($stop) ? 'info' : 'error';
    }

    /** The reset time ("13:00") a usage-limit stop names, or null. */
    public static function usageLimitResetTime(?string $summary): ?string
    {
        return $summary !== null && self::isUsageLimitStop(new self(StopKind::YakStopped, $summary, '')) && preg_match('/resets at (\d{2}:\d{2}) UTC/', $summary, $match) === 1 ? $match[1] : null;
    }

    /** The day ("24 December 2026") a usage-limit stop names for a reset that is more than a day away, or null. */
    public static function usageLimitResetDay(?string $summary): ?string
    {
        return $summary !== null && preg_match('/resets at \d{2}:\d{2} UTC on (\d{1,2} \w+ \d{4})/', $summary, $match) === 1 ? $match[1] : null;
    }

    private const string SANDBOX_OUT_OF_MEMORY = 'The sandbox ran out of memory';

    /**
     * @param  string  $summary  what happened, in one sentence starting "The sandbox ran out of memory"
     */
    public static function sandboxOutOfMemory(string $summary, string $detail): self
    {
        return new self(StopKind::YakStopped, $summary, $detail);
    }

    /**
     * The stop for a sandbox that kept running out of memory, after Yak restarted it and, when the host had room, gave it more.
     *
     * @param  list<array{at: string, limitBytes: int, top: list<array{command: string, count: int, rssBytes: int}>}>  $events  every out-of-memory kill of the turn, oldest first
     */
    public static function sandboxOutOfMemoryAgain(array $events, ?string $biggerLimit, bool $hadRoomForBiggerLimit): self
    {
        $last = $events[count($events) - 1];
        $limit = SandboxMemory::gigabytes($last['limitBytes']);

        $summary = match (true) {
            count($events) === 1 => "The sandbox ran out of memory ({$limit}) and Yak could not restart it.",
            $biggerLimit !== null && $hadRoomForBiggerLimit => "The sandbox ran out of memory again after a restart and a larger limit ({$limit}).",
            $biggerLimit !== null => "The sandbox ran out of memory again after a restart, and the host had no room to give it more than {$limit}.",
            default => "The sandbox ran out of memory again after a restart ({$limit}).",
        };

        $lines = [];

        foreach ($events as $event) {
            $time = CarbonImmutable::parse($event['at'])->utc()->format('H:i') . ' UTC';
            $lines[] = $time . ', limit ' . SandboxMemory::gigabytes($event['limitBytes']) . ': ' . (SandboxMemory::describeTop($event['top'], ' · ') ?: 'no process list');
        }

        return self::sandboxOutOfMemory($summary, implode("\n", $lines));
    }

    /**
     * Claude Code was stopped over and over without the sandbox running out of memory.
     */
    public static function runnerStopped(string $summary, string $detail): self
    {
        return new self(StopKind::YakStopped, $summary, $detail);
    }

    public static function isSandboxOutOfMemoryStop(?string $summary): bool
    {
        return str_starts_with((string) $summary, self::SANDBOX_OUT_OF_MEMORY);
    }

    public static function deployPaused(string $detail): self
    {
        return new self(
            StopKind::YakRetrying,
            'Yak was restarted for an update while working on this.',
            $detail,
        );
    }

    private const string RESTARTED_FOR_UPDATE = 'A Yak update at ';

    /**
     * The run ended because a Yak update restarted the worker, not because anything on the work went wrong.
     */
    public static function restartedForUpdate(?string $branch, CarbonImmutable $updatedAt): self
    {
        return new self(
            StopKind::YakStopped,
            $branch === null || $branch === '' ? 'Yak was updated while this ran.' : "Your changes are saved on {$branch}.",
            self::RESTARTED_FOR_UPDATE . $updatedAt->utc()->format('H:i') . ' UTC stopped this run.',
        );
    }

    public static function isRestartedForUpdateStop(?string $detail): bool
    {
        return str_starts_with((string) $detail, self::RESTARTED_FOR_UPDATE);
    }

    public static function sizeLimit(string $detail): self
    {
        return new self(
            StopKind::NeedsYou,
            "This turned out bigger than Yak's limit for a single task.",
            $detail,
            'a narrower scope',
            true,
        );
    }

    /**
     * @param  list<string>  $activeRepositorySlugs
     */
    public static function repositoryUnknown(array $activeRepositorySlugs, string $detail): self
    {
        return new self(
            StopKind::NeedsYou,
            "Yak couldn't tell which repository this is for.",
            $detail,
            'the repository name' . ($activeRepositorySlugs === [] ? '' : ' (one of: ' . implode(', ', $activeRepositorySlugs) . ')'),
        );
    }
}
