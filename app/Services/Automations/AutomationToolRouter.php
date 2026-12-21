<?php

namespace App\Services\Automations;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Models\AutomationRun;
use App\Models\Connection;
use App\Models\PendingSteeringMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\Automations\Tools\AutomationInventoryHandler;
use App\Services\Automations\Tools\FinishRunHandler;
use App\Services\Automations\Tools\ProposeAutomationHandler;
use App\Services\Automations\Tools\RecordReadingHandler;
use App\Services\Automations\Tools\ScheduleFollowUpHandler;
use App\Services\Automations\Tools\StartThreadHandler;
use App\Services\Automations\Tools\SuggestChangeHandler;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use App\Services\Threads\YakToolRouter;

/**
 * Serves the automation tools and passes every other tool to the router it wraps. In the thread of an
 * automation run it also refuses a connection tool that writes, unless the card allowed it by name.
 */
class AutomationToolRouter implements YakToolRouter
{
    public function __construct(
        private readonly YakToolRouter $inner,
        private readonly ConnectionToolKind $toolKind,
        private readonly SetupThreadGuard $setupGuard,
        private readonly ProposeAutomationHandler $proposeAutomation,
        private readonly FinishRunHandler $finishRun,
        private readonly StartThreadHandler $startThread,
        private readonly ScheduleFollowUpHandler $scheduleFollowUp,
        private readonly RecordReadingHandler $recordReading,
        private readonly SuggestChangeHandler $suggestChange,
        private readonly AutomationInventoryHandler $automationInventory,
    ) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        $refusal = $this->setupGuard->refuse($thread, $call);

        if ($refusal !== null) {
            return $refusal;
        }

        return match ($call->tool) {
            'propose_automation' => $this->proposeAutomation->handle($thread, $call->input),
            'finish_run' => $this->finishRun->handle($thread, $call->input),
            'start_thread' => $this->startThread->handle($thread, $call->input),
            'schedule_follow_up' => $this->scheduleFollowUp->handle($thread, $call->input),
            'record_reading' => $this->recordReading->handle($thread, $call->input),
            'suggest_change' => $this->suggestChange->handle($thread, $call->input),
            'automation_inventory' => $this->automationInventory->handle($thread, $call->input),
            'connection_call' => $this->refuseUnallowedWrite($thread, $call) ?? $this->inner->handle($thread, $call),
            default => $this->inner->handle($thread, $call),
        };
    }

    /**
     * The limits of an automation follow its message: they hold in every turn of its threads and of any thread its
     * message moved to, until a person asks for a turn of their own. When the run of the message is not found, no write is allowed.
     */
    private function refuseUnallowedWrite(Thread $thread, YakToolCall $call): ?YakToolResult
    {
        $turn = ThreadTurns::activeTurn($thread);

        if (! ($turn === null ? $thread->isOfAutomation() : TurnRequester::keepsAutomationLimits($turn))) {
            return null;
        }

        $tool = (string) ($call->input['tool'] ?? '');
        $connection = Connection::query()->where('slug', (string) ($call->input['connection'] ?? ''))->first();
        $message = $turn === null ? null : ThreadTurnMessage::query()->where('task_run_id', $turn->id)->where('source', PendingSteeringMessage::AUTOMATION_SOURCE)->oldest('id')->first();
        // A nudge sends under the key of its run plus a suffix, and its turn keeps the writes of that run.
        $run = $message?->send_key === null ? $this->finishRun->runOf($thread->rootThread()) : AutomationRun::ofSendKey(preg_replace('/-nudge-\d+$/', '', $message->send_key));

        if ($connection === null || $this->toolKind->isRead($connection, $tool) || in_array(ConnectionToolKind::writeName($connection, $tool), $run?->allowedWrites() ?? [], true)) {
            return null;
        }

        return new YakToolResult(true, "{$tool} changes something in {$connection->name}. This automation was not allowed to do that.");
    }
}
