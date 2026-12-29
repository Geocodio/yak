<?php

namespace App\Jobs\Concerns;

use App\Contracts\SandboxShell;
use App\DataTransferObjects\TurnSpeaker;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Exceptions\SandboxCommandFailed;
use App\Exceptions\SandboxServerUnreachable;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Sandboxes\SandboxServers;
use App\Services\TaskAttachmentStager;
use App\Services\ThreadBuilder;
use App\Services\Threads\HeldStepWaits;
use App\Services\Threads\Repos\ThreadRepositoryPrompt;
use App\Services\Threads\ThreadBusy;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadSetupSignals;
use App\Services\Threads\ThreadShell;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\WarmSandboxes;
use App\YakPromptBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The before-turn half of a job that runs on a thread: wake the thread's
 * sandbox, let the job prepare the working tree, stage attachments and write
 * the turn. The job ends after this; the thread driver reports the turn's end
 * and DispatchAfterTurnWork queues the job's finisher.
 *
 * The sandbox is held awake from the wake until the turn holds the thread lock: before that the thread looks idle,
 * and a pause (after a preview cold start, or the scheduled one) would freeze the checkout half way.
 *
 * The consuming job must expose `$task`, `$queuedAt` and `$timeout` properties, use Queueable and define
 * handleError(string).
 *
 * @property YakTask $task
 * @property CarbonImmutable $queuedAt
 * @property int $timeout
 */
trait StartsThreadTurns
{
    use ReportsMissingAccount;

    /** Seconds a held job waits before it asks again whether a usage limit has passed. */
    private const int USAGE_LIMIT_RECHECK_SECONDS = 300;

    /**
     * Returns whether the turn was written. `$promptFor` runs after
     * `$prepareTree`, so it can read what the preparation found.
     *
     * @param  callable(Thread): string  $promptFor
     * @param  callable(SandboxShell, Thread): void  $prepareTree
     * @param  iterable<TaskAttachment>  $attachments
     */
    protected function startThreadTurn(
        Repository $repository,
        TaskRunKind $kind,
        callable $promptFor,
        callable $prepareTree,
        iterable $attachments = [],
        TaskStatus $statusWhileWaiting = TaskStatus::Pending,
    ): bool {
        $pickedUpAt = now();
        $queuedAt = $this->task->dispatched_at ?? $this->queuedAt;
        $held = null;
        $secondTry = "start:{$this->task->id}";

        try {
            $thread = app(ThreadFactory::class)->forTask($this->task);

            if ($this->holdWhileBlocked($thread, $statusWhileWaiting)) {
                return false;
            }

            // Before the tree is prepared: that would throw away what the held request has changed so far.
            if (StepHold::gateClosedFor($thread->id)) {
                throw new HeldStepWaits("Thread {$thread->id} waits for a held step to be answered.");
            }

            $held = $thread;
            app(ThreadSandbox::class)->holdAwake($thread, $this->timeout, $this->setupHolder());
            app(ThreadSetupSignals::class)->begin($thread, 'sandbox');
            $sandboxStartedAt = hrtime(true);

            if (! app(ThreadSandbox::class)->ensureAwake($thread)->ready) {
                app(SandboxServers::class)->isReachable($thread->sandboxServer()) || app(SandboxServers::class)->endSecondTry($secondTry);
                $this->task->update(['status' => $statusWhileWaiting]);
                $this->release(60);

                return false;
            }

            $sandboxMilliseconds = self::millisecondsSince($sandboxStartedAt);

            // ensureAwake has already refreshed the sandbox GitHub token, so the tree fetches below authenticate.
            $shell = ThreadShell::for($thread);
            app(ThreadSetupSignals::class)->checkout($thread, $repository);
            $prepareStartedAt = hrtime(true);
            $prepareTree($shell, $thread);
            $prepareMilliseconds = self::millisecondsSince($prepareStartedAt);
            $prompt = $promptFor($thread);
            $setupFailure = ThreadRepositoryPrompt::setupFailureNotice($thread);

            if ($setupFailure !== null) {
                $prompt = rtrim($prompt) . "\n\n" . $setupFailure;
            }

            $staged = (new TaskAttachmentStager($shell))->stage((string) $thread->sandbox_container, collect($attachments)->all());

            if ($staged !== '') {
                $prompt = rtrim($prompt) . "\n\n" . $staged;
            }

            $thread->forceFill(['append_system_prompt' => YakPromptBuilder::threadSystemPrompt($this->task, $thread)])->save();

            $answeredRound = $this->task->clarificationAnswersAwaitingResume();
            $shownText = $answeredRound === null ? null : YakPromptBuilder::clarificationAnswersShownText($this->task);
            $speaker = $answeredRound === null ? TurnSpeaker::forTask($this->task) : TurnSpeaker::forAnsweredRound($answeredRound);
            $driverId = $this->task->source === YakTask::SOURCE_STACK ? $speaker->user?->id : $this->task->author_user_id ?? $this->task->started_by_user_id;
            $driver = $driverId === null ? null : User::query()->find($driverId);
            app(ThreadSetupSignals::class)->begin($thread, 'agent', $thread->branch);
            $run = app(ThreadTurns::class)->start($this->task, $prompt, $driver, null, shownText: $shownText, answeredQuestions: $answeredRound === null ? null : ThreadBuilder::answeredQuestions($answeredRound), speaker: $speaker);

            $run->forceFill([
                'queue_wait_ms' => max(0, $pickedUpAt->getTimestampMs() - $queuedAt->getTimestampMs()),
                'sandbox_create_ms' => $sandboxMilliseconds,
                'git_prepare_ms' => $prepareMilliseconds,
            ])->save();

            // The turn starter names a run by whether the thread has run before; the job knows which kind of turn it wrote.
            if ($run->kind !== $kind) {
                $run->forceFill(['kind' => $kind])->save();
            }

            app(WarmSandboxes::class)->recordAdoption($thread, $run);
            app(SandboxServers::class)->endSecondTry($secondTry);

            return true;
        } catch (HeldStepWaits) {
            // A held step waits for its answer, however long that takes: the job runs again from the thread's queue after it.
            $this->task->update(['status' => $statusWhileWaiting]);
            app(ThreadTurns::class)->queueHeldStart($thread, $this, Str::headline($kind->value), TurnSpeaker::forTask($this->task));

            return false;
        } catch (SandboxServerUnreachable) {
            // The server went silent after the sandbox was found awake. The next try blocks the thread while it stays so.
            app(SandboxServers::class)->endSecondTry($secondTry);
            $this->task->update(['status' => $statusWhileWaiting]);
            $this->release(60);

            return false;
        } catch (ThreadBusy) {
            // Another turn is starting or running on this thread: wait for it instead of working on the same tree.
            $this->task->update(['status' => $statusWhileWaiting]);
            $this->release(30);

            return false;
        } catch (\Throwable $e) {
            if ($this->isMissingAccountFailure($e)) {
                $this->handleError(self::MISSING_ACCOUNT_MESSAGE);

                return false;
            }

            if ($held !== null && ThreadTurns::activeTurn($held) === null && app(SandboxServers::class)->deservesSecondTry($held->sandboxServer(), $secondTry)) {
                report($e);
                $this->task->update(['status' => $statusWhileWaiting]);
                $this->release(60);

                return false;
            }

            Log::error(class_basename($this) . ' could not start its turn', ['task_id' => $this->task->id, 'error' => $e->getMessage()]);
            $this->handleError($held === null ? $e->getMessage() : SandboxCommandFailed::sentenceFor($e, $held->sandboxServer()));

            return false;
        } finally {
            if ($held !== null) {
                app(ThreadSandbox::class)->releaseHold($held, $this->setupHolder());
            }
        }
    }

    /** The setup's own hold, so an after-turn finisher or another task's setup never releases it. */
    private function setupHolder(): string
    {
        return "setup:{$this->task->id}";
    }

    private static function millisecondsSince(int $startedAtNanoseconds): int
    {
        return (int) round((hrtime(true) - $startedAtNanoseconds) / 1_000_000);
    }

    /**
     * A usage limit or an unusable account blocks the thread before anything is taken for the turn: no turn is
     * written, so no waiting message or note is drained into one that would be stopped. A usage limit makes the job
     * try again later; an invalid or expired account fails the task. A turn waiting for an account slot or a sandbox
     * starts on its own, so it is not held here. Returns whether the job is done for now.
     */
    private function holdWhileBlocked(Thread $thread, TaskStatus $statusWhileWaiting): bool
    {
        $reason = $thread->refresh()->blocked_reason;

        if (! in_array($reason, [ThreadBlockReason::UsageLimit, ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired], true)) {
            return false;
        }

        if ($reason === ThreadBlockReason::UsageLimit) {
            $this->task->update(['status' => $statusWhileWaiting]);
            $this->release(self::USAGE_LIMIT_RECHECK_SECONDS);

            return true;
        }

        $this->handleError("The thread's Claude account is not usable ({$reason->value}). Ask an admin to reconnect it.");

        return true;
    }
}
