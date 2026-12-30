<?php

namespace App\Services\Reviews;

use App\Channels\GitHub\AppService;
use App\Channels\Linear\IssueFetcher;
use App\Channels\Linear\LinearIssueClient;
use App\Models\LinearOauthConnection;
use App\Models\PrReview;
use App\Models\PrReviewFinding;
use App\Models\Repository;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What Yak is told about a pull request before it answers a question about it. It reads GitHub and Linear, so only a
 * queued job calls it. Only the linked issues of shared threads are read, so nothing of a private thread reaches an answer.
 */
class ReviewQuestionContext
{
    private const int TEXT_CHARACTERS = 12_000;

    private const int ISSUES = 5;

    public function __construct(private readonly AppService $github, private readonly IssueFetcher $issues, private readonly LinearIssueClient $linear, private readonly LinearTickets $tickets, private readonly ReviewIssues $shown) {}

    /**
     * @param  User|null  $person  who asks; null for work that everybody who opens the pull request sees
     * @param  string|null  $place  where the question was asked; its issue is read too
     * @return array{text: string, headSha: string}
     */
    public function of(?User $person, Repository $repository, int $number, ?string $place = null): array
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

        foreach ($this->issuesFor($person, $repository, $number, $pullRequest, $place) as $identifier) {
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

    /** Work on a public repository gets nothing private, as in a review of it. */
    private function mayReadLinear(?User $person, Repository $repository): bool
    {
        return ! $repository->isPublicOnGitHub() && $this->tickets->isOpenTo($person);
    }

    /**
     * The issues the review page shows this person, and the one they ask on. A private Linear team they are not in stays
     * out, and every private team stays out of shared work.
     *
     * @param  array<string, mixed>  $pullRequest
     * @return list<string>
     */
    private function issuesFor(?User $person, Repository $repository, int $number, array $pullRequest, ?string $place): array
    {
        if (LinearOauthConnection::active() === null || ! $this->mayReadLinear($person, $repository)) {
            return [];
        }

        $named = ReviewIssues::named(['title' => (string) ($pullRequest['title'] ?? ''), 'headBranch' => (string) data_get($pullRequest, 'head.ref'), 'body' => (string) ($pullRequest['body'] ?? '')]);
        $found = rescue(fn (): array => $this->linear->ticketsOfPullRequestOrFail((string) ($pullRequest['html_url'] ?? ''), $named), []);
        $asked = $place === null ? null : ReviewPlace::parse($place);
        $linked = $person === null ? [] : $this->shown->ofThreads($person, $repository, $number, isSharedOnly: true);
        $read = array_slice(array_values(array_unique([...$linked, ...$found])), 0, self::ISSUES);

        // The order stays when the asked issue is there already: other text would end the Claude session that waits.
        if ($asked?->kind === 'issue' && ! in_array($asked->subject, $read, true)) {
            $read = array_slice([(string) $asked->subject, ...$read], 0, self::ISSUES);
        }

        return array_values(array_filter(
            $read,
            function (string $identifier) use ($person): bool {
                $issue = $this->linear->lookup($identifier)->snapshot;

                return $issue !== null && ($person === null ? ! $issue->isTeamPrivate : $this->tickets->canSee($person, $issue));
            },
        ));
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
