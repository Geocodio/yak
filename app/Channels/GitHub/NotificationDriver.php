<?php

namespace App\Channels\GitHub;

use App\Channels\Contracts\NotificationDriver as NotificationDriverContract;
use App\Enums\NotificationType;
use App\Models\Repository;
use App\Models\YakTask;
use App\Support\TaskPageUrl;

class NotificationDriver implements NotificationDriverContract
{
    public function __construct(private readonly AppService $gitHubAppService) {}

    public function send(YakTask $task, NotificationType $type, string $message): void
    {
        $installationId = (int) config('yak.channels.github.installation_id');
        $repo = Repository::githubNameFor((string) $task->repo);

        if ($installationId === 0 || $repo === '' || $task->pr_url === null) {
            return;
        }

        $prNumber = $this->extractPrNumber($task->pr_url);

        if ($prNumber === null) {
            return;
        }

        $dashboardLink = $this->taskDashboardLink($task);
        $body = $this->formatComment($type, $message, $dashboardLink);

        $this->gitHubAppService
            ->installationClient($installationId)
            ->post("https://api.github.com/repos/{$repo}/issues/{$prNumber}/comments", [
                'body' => $body,
            ]);
    }

    private function formatComment(NotificationType $type, string $message, ?string $dashboardLink): string
    {
        return $dashboardLink === null ? $message : "{$message}\n\n[View on Dashboard]({$dashboardLink})";
    }

    private function extractPrNumber(string $prUrl): ?int
    {
        if (preg_match('#/pull/(\d+)#', $prUrl, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    private function taskDashboardLink(YakTask $task): ?string
    {
        return TaskPageUrl::forGitHub($task);
    }
}
