<?php

namespace App\Services\Automations;

use App\Enums\BuiltInAutomation;
use App\Enums\TaskMode;
use App\Enums\ThreadSource;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ObservationRecorder;
use App\Services\TaskLogger;
use App\Services\Threads\ThreadAccountUnavailable;
use App\Services\Threads\ThreadOrigin;
use App\Services\Threads\ThreadStarter;
use Closure;

/**
 * Starts the work of a built-in job as a thread: its task keeps the source of the job, its external id and its
 * context, so the rules that key on the source see no change. The claim closure of the engine runs in the same
 * transaction as the thread and the task. The run on the board is recorded here too.
 */
class BuiltInStarter
{
    public function __construct(private readonly ThreadStarter $starter, private readonly BuiltInRuns $runs) {}

    /**
     * @param  string|array<string, mixed>  $context  an array is encoded; a string is stored as it is, for a context that was cut to a size
     * @param  Closure(YakTask): void|null  $claim  runs in the transaction that creates the thread and its task; a throw leaves neither
     * @param  bool  $launches  false when the caller starts the first turn after its own transaction, with {@see launch()}
     * @return YakTask|null null when no account can run it, which is written on the Observations page
     */
    public function start(BuiltInAutomation $builtIn, string $repository, TaskMode $mode, string $description, string $externalId, string|array $context, ?string $externalUrl = null, ?User $responsible = null, ?string $responsibleName = null, ?Closure $claim = null, bool $launches = true): ?YakTask
    {
        try {
            $thread = $this->starter->start(
                null, $repository, $mode, $description, null, null,
                source: ThreadSource::Automation,
                taskSource: $builtIn->value,
                externalId: $externalId,
                context: is_array($context) ? $context : null,
                responsible: $responsible,
                claim: function (YakTask $task) use ($context, $externalUrl, $responsibleName, $claim): void {
                    $task->forceFill(array_filter([
                        'external_url' => $externalUrl,
                        'context' => is_string($context) ? $context : null,
                        'responsible_name' => $responsibleName,
                    ], fn (mixed $value): bool => $value !== null))->save();

                    // The thread says where it came from as it did when the task made it: its source, reference and link.
                    $origin = app(ThreadOrigin::class)->forRequest($task);
                    Thread::query()->withoutGlobalScopes()->whereKey($task->thread_id)->update([
                        'source' => $origin['source']->value,
                        'source_reference' => $origin['source_reference'],
                        'source_url' => $origin['source_url'],
                    ]);

                    $claim?->__invoke($task);
                },
                launches: false,
                jobClass: $builtIn === BuiltInAutomation::TunePrReviews ? ResearchYakJob::class : RunYakJob::class,
            );
        } catch (ThreadAccountUnavailable $exception) {
            ObservationRecorder::declined(
                source: $builtIn->value,
                kind: str_replace('-', '_', $builtIn->value) . '.no_account',
                summary: "\"{$builtIn->label()}\" had work in {$repository}, but no Claude account can run it: {$exception->getMessage()}",
                repo: $repository,
                subject: $externalId,
                referenceUrl: $externalUrl,
            );

            return null;
        }

        $task = $thread->tasks()->firstOrFail();
        TaskLogger::info($task, 'Task created', ['source' => $builtIn->value, 'repo' => $repository]);
        $this->runs->started($builtIn, $task);

        if ($launches) {
            $this->launch($task);
        }

        return $task;
    }

    /**
     * Starts the first turn of a task that {@see start()} made with `$launches` false.
     */
    public function launch(YakTask $task): void
    {
        $builtIn = BuiltInAutomation::from((string) $task->source);

        $this->starter->launch($task->thread()->firstOrFail(), $task, jobClass: $builtIn === BuiltInAutomation::TunePrReviews ? ResearchYakJob::class : RunYakJob::class);
    }
}
