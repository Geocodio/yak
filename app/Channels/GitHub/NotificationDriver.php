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

        if ($installationId === 0 || (string) $task->repo === '') {
            return;
        }

        $issue = GitHubIssue::answeredOn($task);
        $comment = $issue === null ? null : IssueComment::for($task, $type, $message);

        if ($issue !== null && $comment !== null) {
            // The readers of a public issue learn nothing about work that a person moved to another repository.
            if (! $issue->isInRepositoryOf($task) && Repository::isPublicByName($issue->repo)) {
                return;
            }

            $this->comment($installationId, $issue->repo, $issue->number, $this->withLink($comment, 'Open in Yak', TaskPageUrl::forGitHub($task, $type === NotificationType::Clarification ? 'questions' : null)));

            return;
        }

        $prNumber = $task->pr_url === null ? null : $this->extractPrNumber($task->pr_url);

        // Progress of work asked for on an issue is for nobody: not for the issue, and not for the pull request either.
        if ($prNumber === null || ($issue !== null && $type !== NotificationType::Error)) {
            return;
        }

        $this->comment($installationId, (string) $task->repo, $prNumber, $this->withLink($message, 'View on Dashboard', $this->taskDashboardLink($task)));
    }

    private function comment(int $installationId, string $repo, int $number, string $body): void
    {
        if (Repository::isPublicByName($repo)) {
            $body = $this->withoutPageLinks($body);
        }

        $response = $this->gitHubAppService
            ->installationClient(Repository::installationIdFor($repo, $installationId))
            ->post('https://api.github.com/repos/' . Repository::githubNameFor($repo) . "/issues/{$number}/comments", [
                'body' => $body,
            ]);

        $exception = $response->toException();

        if ($exception === null) {
            return;
        }

        // A refusal, such as a locked issue, stays one. Anything else is worth the job's next try.
        if (! $response->clientError()) {
            throw $exception;
        }

        report($exception);
    }

    private function withLink(string $message, string $label, ?string $url): string
    {
        return $url === null ? $message : "{$message}\n\n[{$label}]({$url})";
    }

    /**
     * Takes the addresses of this Yak out of a text for a public repository, whatever the caller wrote. This Yak is the
     * app's own host and its subdomains, which include the preview hosts. A markdown or HTML link keeps its words, an
     * image goes away, and any other address becomes the word Yak. Only a token link to an image or video
     * (`/artifacts/public/...`, no `..`) works without a sign-in and stays. Nothing else in the text changes.
     */
    private function withoutPageLinks(string $text): string
    {
        $bases = array_filter([parse_url(url('/'), PHP_URL_HOST), ltrim((string) config('yak.deployments.hostname_suffix'), '.')]);

        if ($bases === []) {
            return $text;
        }

        $host = '(?:[a-z0-9-]+\.)*(?:' . implode('|', array_map(fn (string $base): string => preg_quote($base, '~'), $bases)) . ')';
        $address = "https?://{$host}(?::\\d+)?(?![\\w-]|\\.\\w)(?:[/?#][^\\s<>\"'`)\\]]*)?";
        $isToken = function (string $url): bool {
            $path = (string) parse_url($url, PHP_URL_PATH);

            return str_starts_with($path, '/artifacts/public/') && ! str_contains(rawurldecode(rawurldecode($path)), '..');
        };

        $text = (string) preg_replace_callback("~!\\[[^\\]]*\\]\\(<?({$address})>?\\)~i", fn (array $match): string => $isToken($match[1]) ? $match[0] : '', $text);
        $text = (string) preg_replace_callback("~\\[([^\\]]*)\\]\\(<?({$address})>?\\)~i", fn (array $match): string => $isToken($match[2]) ? $match[0] : $match[1], $text);
        $text = (string) preg_replace_callback("~<img\\b[^>]*\\bsrc=\"({$address})\"[^>]*>~i", fn (array $match): string => $isToken($match[1]) ? $match[0] : '', $text);
        $text = (string) preg_replace_callback("~<a\\b[^>]*\\bhref=\"({$address})\"[^>]*>(.*?)</a>~is", fn (array $match): string => $isToken($match[1]) ? $match[0] : $match[2], $text);

        return (string) preg_replace_callback("~<?({$address})>?~i", fn (array $match): string => $isToken($match[1]) ? $match[0] : 'Yak', $text);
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
