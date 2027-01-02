<?php

namespace App\Services;

use App\Enums\BuiltInAutomation;
use App\Enums\NotificationType;
use App\Enums\TaskMode;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Log;

/**
 * Decides who gets a Slack direct message about a task event. Slack tasks
 * reach people through thread mentions and GitHub tasks through the pull
 * request, so only Linear, dashboard, email and automated tasks send direct
 * messages. The starter, or the owner they handed the thread to, hears about every event that needs a person,
 * including the result of a follow-up on their task. A different responsible
 * user hears only once, when the pull request is first ready, or, for a
 * ci-failure task, when it fails or ends without a pull request.
 */
class DirectMessageRecipients
{
    private const array STARTER_SOURCES = ['linear', 'dashboard', 'email'];

    private const array RESPONSIBLE_SOURCES = ['linear', 'dashboard', 'sentry', 'flaky-test', 'ci-failure'];

    private const array PUSHING_TYPES = [
        NotificationType::Clarification,
        NotificationType::HeldStep,
        NotificationType::Reminder,
        NotificationType::Result,
        NotificationType::Error,
        NotificationType::Cancelled,
        NotificationType::TuningSuggestions,
    ];

    /**
     * @return list<User>
     */
    public function for(YakTask $task, NotificationType $type): array
    {
        if (! in_array($type, self::PUSHING_TYPES, true)) {
            return [];
        }

        if ($type === NotificationType::TuningSuggestions) {
            return $task->source === BuiltInAutomation::TunePrReviews->value ? $this->admins() : [];
        }

        $recipients = [];

        $starter = in_array($task->source, self::STARTER_SOURCES, true) ? $task->standInFor($task->startedBy) : null;

        if ($starter !== null) {
            $recipients[] = $starter;
        }

        $responsible = in_array($task->source, self::RESPONSIBLE_SOURCES, true) ? $task->responsibleUser : null;

        if ($responsible !== null
            && ($this->isPullRequestReady($task, $type) || $this->isUnfixedCiFailure($task, $type))
            && ! $responsible->is($starter)) {
            $recipients[] = $responsible;
        }

        return array_values(array_filter($recipients, function (User $user) use ($task): bool {
            if ($user->direct_messages_enabled) {
                return true;
            }

            Log::channel('yak')->info('Direct message skipped, turned off by the user', ['user_id' => $user->id, 'task_id' => $task->id]);

            return false;
        }));
    }

    /**
     * The weekly digest of review tuning suggestions goes to every admin who has direct messages on.
     *
     * @return list<User>
     */
    private function admins(): array
    {
        return array_values(User::query()->where('direct_messages_enabled', true)->get()->filter(fn (User $user): bool => $user->isAdmin())->all());
    }

    /**
     * A ci-failure task has no starter to tell and no pull request to carry
     * the news, so its responsible user hears when it fails or ends without a
     * pull request. CiFailureNotificationGate decides whether a repeat is
     * worth another message.
     */
    private function isUnfixedCiFailure(YakTask $task, NotificationType $type): bool
    {
        return $task->source === 'ci-failure'
            && ($type === NotificationType::Error || ($type === NotificationType::Result && $task->pr_url === null));
    }

    private function isPullRequestReady(YakTask $task, NotificationType $type): bool
    {
        return $type === NotificationType::Result
            && $task->pr_url !== null
            && $task->parent_task_id === null
            && $task->mode !== TaskMode::Setup;
    }
}
