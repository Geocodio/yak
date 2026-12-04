<?php

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Jobs\SendNotificationJob;
use App\Models\YakTask;
use App\Services\ClarificationMessage;
use App\Services\TaskLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('yak:cleanup')]
#[Description('Remind people about questions left open for a few days; questions never expire')]
class CleanupExpiredClarificationsCommand extends Command
{
    public function handle(): int
    {
        $this->sendReminders();

        return self::SUCCESS;
    }

    private function sendReminders(): void
    {
        $tasks = YakTask::where('status', TaskStatus::AwaitingClarification)
            ->whereNotNull('clarification_reminder_at')
            ->where('clarification_reminder_at', '<=', now())
            ->get();

        foreach ($tasks as $task) {
            $task->update(['clarification_reminder_at' => null]);

            TaskLogger::info($task, 'Clarification reminder sent');

            $numberedOptions = collect($task->clarification_options ?? [])
                ->map(fn (string $option, int $index): string => ($index + 1) . '. ' . $option)
                ->implode("\n");

            $hasQuestions = $task->pendingClarificationQuestions() !== [];
            $message = $hasQuestions
                ? ClarificationMessage::reminder($task)
                : rtrim("Still waiting on an answer to my question.\n{$numberedOptions}");

            SendNotificationJob::dispatch($task, NotificationType::Reminder, $message, personalize: ! $hasQuestions);
        }

        $this->components->info("Sent {$tasks->count()} reminder(s).");
    }
}
