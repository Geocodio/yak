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

        if (Repository::isPublicByName((string) $task->repo)) {
            $body = $this->withoutPageLinks($body);
        }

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

    /**
     * Takes the links to pages of this Yak out of a text for a public repository, whatever the caller wrote: a
     * markdown link keeps its words, a bare address goes away. Links to images and videos by token work without a
     * sign-in and stay.
     */
    private function withoutPageLinks(string $text): string
    {
        $host = preg_quote(rtrim(url('/'), '/'), '~');
        $isPage = fn (string $url): bool => ! str_starts_with((string) parse_url($url, PHP_URL_PATH), '/artifacts/public/');

        $text = (string) preg_replace_callback("~(!?)\\[([^\\]]*)\\]\\(({$host}(?:[/?#][^\\s)]*)?)\\)~", fn (array $match): string => $isPage($match[3]) ? ($match[1] === '' ? $match[2] : '') : $match[0], $text);
        $text = (string) preg_replace_callback("~<a\\b[^>]*href=\"({$host}(?:[/?#][^\"]*)?)\"[^>]*>(.*?)</a>~s", fn (array $match): string => $isPage($match[1]) ? $match[2] : $match[0], $text);
        $text = (string) preg_replace_callback("~{$host}(?:[/?#][^\\s)\"<>]*)?~", fn (array $match): string => $isPage($match[0]) ? '' : $match[0], $text);
        $text = (string) preg_replace('~\\[\\]\\(\\)|(?<=\\S)[ \\t]{2,}~', ' ', $text);

        return (string) preg_replace('~[ \\t]+(\\n|$)~', '$1', $text);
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
