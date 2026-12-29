<?php

namespace App\Services\Reviews;

use App\Channels\GitHub\AppService;
use App\Channels\Linear\IssueFetcher;
use App\Enums\ConnectionKind;
use App\Models\Connection;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What Yak is told about a pull request before it answers a question about it. It reads GitHub and Linear, so only a
 * queued job calls it. No thread is read here, so nothing of a private thread can reach an answer.
 */
class ReviewQuestionContext
{
    private const int TEXT_CHARACTERS = 12_000;

    private const int ISSUES = 5;

    public function __construct(private readonly AppService $github, private readonly IssueFetcher $issues, private readonly ConnectionAccess $access) {}

    /**
     * @param  User|null  $person  who asks; null for work that everybody who opens the pull request sees
     * @return array{text: string, headSha: string}
     */
    public function of(?User $person, Repository $repository, int $number): array
    {
        $name = Repository::githubNameFor($repository->slug);
        $installationId = (int) config('yak.channels.github.installation_id');
        $pullRequest = $this->github->getPullRequestOrFail($installationId, $name, $number) ?? throw new RuntimeException('GitHub does not have this pull request.');
        $headSha = (string) data_get($pullRequest, 'head.sha');
        $title = (string) ($pullRequest['title'] ?? '');
        $body = (string) ($pullRequest['body'] ?? '');

        $parts = [
            "Pull request {$name}#{$number}: {$title}",
            $this->block('description', $this->numbered($body)),
        ];

        preg_match_all('/\b[A-Z][A-Z0-9]*-\d+\b/', $title . "\n" . $body . "\n" . strtoupper((string) data_get($pullRequest, 'head.ref')), $found);

        foreach ($this->mayReadLinear($person, $repository) ? array_slice(array_unique($found[0]), 0, self::ISSUES) : [] as $identifier) {
            $issue = $this->issues->fetchWithComments($identifier);

            if ($issue !== null) {
                $comments = implode("\n\n", array_map(fn (array $comment): string => "Comment by {$comment['author']} on {$comment['createdAt']}:\n{$comment['body']}", $issue['comments']));
                $parts[] = $this->block("issue {$identifier}", "{$issue['title']}\n" . $this->numbered($issue['description']) . ($comments === '' ? '' : "\n\nComments, oldest first:\n{$comments}"));
            }
        }

        $checks = array_map(fn (array $check): string => "{$check['name']}: " . ($check['conclusion'] ?? $check['status'] ?? 'unknown'), rescue(fn () => $this->github->listCheckRuns($installationId, $name, $headSha), []));
        $parts[] = $this->block('checks', implode("\n", $checks));
        $parts[] = $this->block('yak_review', $this->yakReview($repository, $number));

        return [
            'text' => SecretRedactor::redact(implode("\n\n", array_filter($parts))),
            'headSha' => $headSha,
        ];
    }

    /**
     * Yak reads with its own sign-in, so the rule of the Linear connection for who may use it is checked here. Work on a
     * public repository gets nothing private, as in a review of it.
     */
    private function mayReadLinear(?User $person, Repository $repository): bool
    {
        return ! $repository->isPublicOnGitHub() && Connection::query()->where('kind', ConnectionKind::Linear)->get()->every(fn (Connection $linear): bool => $this->access->mayUse($person, $linear));
    }

    private function yakReview(Repository $repository, int $number): string
    {
        $review = PrReview::query()->withoutGlobalScopes()->where('repo', $repository->slug)->where('pr_number', $number)->latest('id')->first();

        if ($review === null) {
            return '';
        }

        return PrReviewFinding::query()->withoutGlobalScopes()->where('repo', $repository->slug)->where('pr_number', $number)->oldest('id')->get()
            ->map(fn (PrReviewFinding $finding): string => "{$finding->file_path}:{$finding->line_number} ({$finding->severity}" . ($finding->resolution_status === null ? '' : ", {$finding->resolution_status}") . "): {$finding->body}")
            ->implode("\n\n") ?: 'Yak reviewed it and found nothing.';
    }

    /** Lines carry their number, so an answer can point at one. */
    private function numbered(string $text): string
    {
        $lines = $text === '' ? [] : explode("\n", str_replace("\r", '', $text));

        return implode("\n", array_map(fn (string $line, int $index): string => ($index + 1) . ": {$line}", $lines, array_keys($lines)));
    }

    private function block(string $name, string $text): string
    {
        // A closing tag inside the text must not end the block, so angle brackets of tags are defused.
        return $text === '' ? '' : "<{$name}>\n" . str_replace('</', '< /', Str::limit($text, self::TEXT_CHARACTERS)) . "\n</{$name}>";
    }
}
