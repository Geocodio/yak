<?php

namespace App\Jobs\Automations;

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Thread;
use App\Services\Automations\AutomationEventDrain;
use App\Services\Automations\AutomationEvents;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\AutomationRunner;
use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Goes on with a run that a web request recorded: its code steps read GitHub and CI, then the thread starts.
 */
class ProceedAutomationRunJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    /**
     * A script job makes a sandbox, runs the script for up to 150 s and deletes the sandbox, one after the other. The
     * `yak-scripts` worker kills a job after 900 s, so the job stops itself just before that.
     */
    public const int SCRIPT_TIMEOUT_SECONDS = 870;

    /** Scripts have a worker of their own, so they never wait behind a deploy and a burst of them never holds one up. */
    public const string SCRIPT_QUEUE = 'yak-scripts';

    /** How long a drain may hold the job back, counted from its first start, never from its dispatch. */
    public const int HOLD_SECONDS = 3600;

    /** retryUntil() lets a drain hold the job for long; an error or a timeout still ends it at once, so a script never runs twice. */
    public int $maxExceptions = 1;

    public bool $failOnTimeout = true;

    /** Whether the automation was on when the run started. A job queued before this was known reads as on, the safe side. */
    public bool $wasActive = true;

    /** What the check of a check run read, in words. A job queued before this was known has none, as before. */
    public ?string $checkText = null;

    public function __construct(public int $runId, public ?int $continuedThreadId = null, bool $wasActive = true, ?string $checkText = null)
    {
        $this->wasActive = $wasActive;
        $this->checkText = $checkText;
    }

    /**
     * A deploy that is draining holds the job back instead of killing it half-way through a script, which would end
     * the run as failed. The hour it may be held counts from the job's first start, so scripts that wait in a long
     * queue behind each other never use it up.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [$this->failWhenHeldTooLong(...), new PausesDuringDrain];
    }

    /**
     * Laravel reads this once, at dispatch, and fails a job popped after it. Releases count as attempts, so it is the
     * outer bound of a job that waits in its queue; the hold of a drain is counted from the start, above.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDay();
    }

    /** When a worker first took the job of the run, as a timestamp; null while it waits in its queue. */
    public static function startedAt(int $runId): ?int
    {
        $startedAt = Cache::get("automation-run:{$runId}:steps-started");

        return is_int($startedAt) ? $startedAt : null;
    }

    private function failWhenHeldTooLong(self $job, Closure $next): mixed
    {
        Cache::add("automation-run:{$this->runId}:steps-started", now()->getTimestamp(), now()->addDay());

        if (now()->getTimestamp() - (self::startedAt($this->runId) ?? now()->getTimestamp()) > self::HOLD_SECONDS) {
            $this->fail();

            return null;
        }

        return $next($job);
    }

    public function handle(AutomationRunner $runner): void
    {
        $run = AutomationRun::query()->with('automation')->find($this->runId);

        if ($run === null || $run->state !== AutomationRunState::Waiting) {
            return;
        }

        // The card may have changed or been switched off since the request: the run only goes on with the card it started on.
        $refusal = DB::transaction(function () use ($run): ?string {
            $automation = Automation::query()->lockForUpdate()->find($run->automation_id);
            $locked = AutomationRun::query()->lockForUpdate()->find($run->id);

            if ($automation === null || $locked === null || $locked->state !== AutomationRunState::Waiting) {
                return '';
            }

            $refusal = match (true) {
                $automation->current_version_id !== $run->automation_version_id => 'It changed a moment ago.',
                // A person may try an automation that is off; a run that started while it was on stops once it is switched off.
                ($run->reason !== AutomationRunReason::Manual || $this->wasActive) && ! $automation->is_active && ! $automation->is_draft => 'It was switched off before the run went on.',
                default => null,
            };

            if ($refusal !== null) {
                $locked->forceFill(['state' => AutomationRunState::Skipped, 'headline' => $refusal, 'finished_at' => now()])->save();
            }

            return $refusal;
        });

        if ($refusal !== null) {
            // The drain let go of the events when the run was recorded, so a run refused here dropped them.
            if ($refusal !== '' && $run->reason === AutomationRunReason::Event) {
                AutomationEvents::countDropped($run->automation_id, AutomationEventDrain::eventCount($run->payload));
            }

            if ($refusal !== '') {
                $runner->endIncidentOfSkippedCheck($run->automation, $run);
            }

            return;
        }

        $continued = $this->continuedThreadId === null ? null : Thread::query()->withoutGlobalScopes()->find($this->continuedThreadId);

        $runner->proceed($run->automation->refresh(), $run->refresh(), $run->payload, $run->reading, $this->checkText, $continued);
    }

    /**
     * A job that timed out or was killed would leave its run waiting for good, and the next run blocked behind it.
     */
    public function failed(?Throwable $exception = null): void
    {
        $run = AutomationRun::query()->with('automation')->find($this->runId);

        if ($run !== null && $run->state === AutomationRunState::Waiting) {
            app(AutomationOutcomes::class)->failed($run, 'The steps before the agent did not finish.');
        }
    }
}
