<?php

namespace Tests\Support;

use App\Models\GitHubInstallationToken;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * GitHub for the tests of the review page: one pull request with the pending review of each person and the viewed files,
 * which change the way GitHub changes them. The app reads the same pull request for the reviews list. `refuse()` makes one mutation fail.
 */
final class FakeReviewGitHub
{
    /** @var array{id: string, commit?: string, comments: list<array{id: string, path: string, side: string, line: int, startLine: ?int, body: string}>}|null */
    public ?array $pending = null;

    /** @var list<array{login: string, state: string, submittedAt: string, url: string, commit: array{oid: string}, body: string, comments: int}> */
    public array $sent = [];

    /** @var array<string, string> */
    public array $files = ['app/Exports/InvoiceExport.php' => 'UNVIEWED', 'tests/Feature/InvoiceExportTest.php' => 'VIEWED'];

    /** @var array<string, mixed> */
    public array $pull = [];

    /** @var list<string> the mutations in the order they came */
    public array $mutations = [];

    /** @var list<int> lines the diff does not have */
    public array $missingLines = [];

    /** @var list<string> files whose viewed mark GitHub refuses, while it takes the others */
    public array $refusedFiles = [];

    /** @var array<string, array<string, mixed>|null> the pending reviews of the people who do not ask now */
    private array $pendingOf = [];

    /** Who asks now, with their `pending`. The token of a person is `gho_` and their login. */
    private ?string $person = null;

    /** Runs with the name of a mutation while GitHub works on it. */
    public ?Closure $during = null;

    /** @var array<string, array{type: ?string, message: string, isDone: bool}> */
    private array $refusals = [];

    public static function start(string $headSha): self
    {
        $github = new self;
        $github->pull = ['headRefOid' => $headSha];
        GitHubInstallationToken::query()->updateOrCreate(['installation_id' => 1], ['token' => 'app', 'expires_at' => now()->addHour()]);
        config(['yak.channels.github.installation_id' => 1]);
        Http::fake(['api.github.com/repos/*/commits*' => Http::response([]), 'api.github.com/graphql' => function (Request $request) use ($github) {
            $token = Str::after($request->header('Authorization')[0] ?? '', 'Bearer ');

            return str_starts_with($token, 'gho_')
                ? $github->ask(Str::after($token, 'gho_'))->answer((string) $request['query'], (array) $request['variables'])
                : Http::response(['data' => ['repository' => ['pullRequest' => $github->listed()]]]);
        }]);

        return $github;
    }

    /** Makes this person the one who asks: `pending` is then theirs. */
    public function ask(string $login): self
    {
        if ($this->person !== null && $this->person !== $login) {
            $this->pendingOf[$this->person] = $this->pending;
            $this->pending = $this->pendingOf[$login] ?? null;
        }

        $this->person = $login;

        return $this;
    }

    /** The person sends their pending review on GitHub. */
    public function sendOnGitHub(string $login): void
    {
        $this->ask($login)->send(['event' => 'COMMENT', 'body' => '']);
    }

    /**
     * The pull request as the app reads it for the reviews list, without what only one person sees.
     *
     * @return array<string, mixed>
     */
    private function listed(): array
    {
        $pull = $this->read();
        $senders = array_column($this->sent, 'login');

        return [
            ...$pull, 'isCrossRepository' => false, 'updatedAt' => now()->toIso8601String(), 'assignees' => ['nodes' => []],
            'commits' => ['totalCount' => count($pull['commits']['nodes']), 'nodes' => [['commit' => ['statusCheckRollup' => ['state' => 'SUCCESS']]]]],
            // Who sent a review is not asked any more.
            'reviewRequests' => ['nodes' => array_values(array_filter($pull['reviewRequests']['nodes'], fn (array $request): bool => ! in_array($request['requestedReviewer']['login'], $senders, true)))],
            'reviews' => ['nodes' => array_map(fn (array $review): array => ['state' => $review['state'], 'submittedAt' => $review['submittedAt'], 'commit' => $review['commit'], 'author' => ['login' => $review['login'], 'name' => $review['login']]], $this->sent)],
        ];
    }

    /**
     * @param  bool  $isDone  GitHub does it and only its answer gets lost
     */
    public function refuse(string $mutation, string $message, ?string $type = null, bool $isDone = false): void
    {
        $this->refusals[$mutation] = ['type' => $type, 'message' => $message, 'isDone' => $isDone];
    }

    public function accept(): void
    {
        $this->refusals = [];
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    private function answer(string $query, array $variables): mixed
    {
        if (str_contains($query, 'repository0:')) {
            preg_match_all('/pull(\d+):/', $query, $numbers);
            $pulls = [];

            foreach ($numbers[1] as $number) {
                $isPending = $this->pending !== null && (int) $number === $this->read()['number'];
                $pulls["pull{$number}"] = ['reviews' => ['nodes' => $isPending ? [['comments' => ['nodes' => array_map(fn (array $comment): array => ['id' => $comment['id']], $this->pending['comments'])]]] : []]];
            }

            return Http::response(['data' => ['repository0' => $pulls]]);
        }

        if (preg_match('/^mutation.*?\{ (?:\w+: )?(\w+)\(/s', $query, $match) !== 1) {
            return Http::response(['data' => ['repository' => ['pullRequest' => $this->read()]]]);
        }

        $this->mutations[] = $match[1];
        $this->during?->__invoke($match[1]);
        $refusal = $this->refusals[$match[1]] ?? null;
        $data = $refusal === null || $refusal['isDone'] ? $this->change($match[1], $query, $variables) : null;

        return $refusal === null
            ? Http::response(['data' => $data])
            : Http::response(['data' => null, 'errors' => [['message' => $refusal['message'], ...($refusal['type'] === null ? [] : ['type' => $refusal['type']])]]]);
    }

    /**
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    private function change(string $mutation, string $query, array $variables): array
    {
        $input = $variables['input'] ?? [];

        switch ($mutation) {
            case 'addPullRequestReview':
                if (isset($input['event'])) {
                    return ['addPullRequestReview' => ['pullRequestReview' => ['url' => $this->send($input)]]];
                }

                expect($this->pending)->toBeNull('GitHub allows one pending review per person.');
                $this->pending = ['id' => 'PRR_pending', 'commit' => $input['commitOID'], 'comments' => []];

                return ['addPullRequestReview' => ['pullRequestReview' => ['id' => 'PRR_pending']]];
            case 'submitPullRequestReview':
                return ['submitPullRequestReview' => ['pullRequestReview' => ['url' => $this->send($input)]]];
            case 'addPullRequestReviewThread':
                if (in_array($input['line'], $this->missingLines, true)) {
                    return ['addPullRequestReviewThread' => ['thread' => null]];
                }

                $id = 'PRRC_' . count($this->mutations);
                $this->pending['comments'][] = ['id' => $id, 'path' => $input['path'], 'side' => $input['side'], 'line' => $input['line'], 'startLine' => $input['startLine'] ?? null, 'body' => $input['body']];

                return ['addPullRequestReviewThread' => ['thread' => ['comments' => ['nodes' => [['id' => $id]]]]]];
            case 'updatePullRequestReviewComment':
                foreach ($this->pending['comments'] ?? [] as $index => $comment) {
                    if ($comment['id'] === $variables['id']) {
                        $this->pending['comments'][$index]['body'] = $variables['body'];
                    }
                }

                return ['updatePullRequestReviewComment' => ['pullRequestReviewComment' => ['id' => $variables['id']]]];
            case 'deletePullRequestReviewComment':
                $this->pending['comments'] = array_values(array_filter($this->pending['comments'] ?? [], fn (array $comment): bool => $comment['id'] !== $variables['id']));

                return ['deletePullRequestReviewComment' => ['clientMutationId' => null]];
            default:
                preg_match_all('/(file\d+): (\w+)\(input: \{pullRequestId: \$id, path: \$(path\d+)/', $query, $marks, PREG_SET_ORDER);
                $data = [];

                foreach ($marks as [, $alias, $mark, $variable]) {
                    if (in_array($variables[$variable], $this->refusedFiles, true)) {
                        $data[$alias] = null;

                        continue;
                    }

                    $this->files[$variables[$variable]] = $mark === 'markFileAsViewed' ? 'VIEWED' : 'UNVIEWED';
                    $data[$alias] = ['clientMutationId' => null];
                }

                return $data;
        }
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function send(array $input): string
    {
        $url = 'https://github.com/acme/api/pull/7#pullrequestreview-' . (count($this->sent) + 1);
        $this->sent[] = ['login' => (string) $this->person, 'state' => ['APPROVE' => 'APPROVED', 'COMMENT' => 'COMMENTED', 'REQUEST_CHANGES' => 'CHANGES_REQUESTED'][$input['event']], 'submittedAt' => now()->toIso8601String(), 'url' => $url, 'commit' => ['oid' => $input['commitOID'] ?? $this->pending['commit'] ?? $this->pull['headRefOid']], 'body' => $input['body'], 'comments' => count($this->pending['comments'] ?? [])];
        $this->pending = null;

        return $url;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        $jane = ['__typename' => 'User', 'login' => 'jane', 'name' => 'Jane Cooper', 'avatarUrl' => null];
        $threads = array_map(fn (array $comment): array => [
            'id' => 'PRRT_' . $comment['id'], 'path' => $comment['path'], 'diffSide' => $comment['side'], 'line' => $comment['line'], 'startLine' => $comment['startLine'], 'originalLine' => $comment['line'], 'originalStartLine' => null, 'isResolved' => false, 'isOutdated' => false,
            'comments' => ['nodes' => [['id' => $comment['id'], 'body' => $comment['body'], 'createdAt' => '2026-03-01T10:00:00Z', 'url' => 'https://github.com/acme/api/pull/7#c', 'state' => 'PENDING', 'viewerDidAuthor' => true, 'author' => $jane]]],
        ], $this->pending['comments'] ?? []);

        return [
            'id' => 'PR_7', 'number' => 7, 'title' => 'Export invoices as CSV', 'url' => 'https://github.com/acme/api/pull/7', 'state' => 'OPEN', 'isDraft' => false, 'createdAt' => '2026-02-26T10:00:00Z',
            'body' => "Exports the invoices.\n\n- One row for each invoice", 'baseRefName' => 'main', 'headRefName' => 'eng-12-csv-export', 'additions' => 83, 'deletions' => 1, 'changedFiles' => count($this->files), 'viewerDidAuthor' => false, 'reviewDecision' => 'REVIEW_REQUIRED',
            'author' => ['__typename' => 'User', 'login' => 'noor', 'name' => 'Noor Sand', 'avatarUrl' => null],
            'latestReviews' => ['nodes' => []], 'reviewRequests' => ['nodes' => [['requestedReviewer' => $jane]]],
            'mine' => ['nodes' => array_slice($this->sent, -1)],
            'commits' => ['nodes' => [['commit' => ['oid' => $this->pull['headRefOid'], 'messageHeadline' => 'Add the export', 'committedDate' => '2026-02-26T10:00:00Z', 'author' => ['name' => 'Noor Sand', 'user' => ['login' => 'noor', 'name' => 'Noor Sand']], 'parents' => ['nodes' => [['oid' => str_repeat('0', 40)]]]]]]],
            'head' => ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => [['__typename' => 'CheckRun', 'name' => 'Browser tests', 'status' => 'COMPLETED', 'conclusion' => 'FAILURE', 'detailsUrl' => null], ['__typename' => 'CheckRun', 'name' => 'Browser tests', 'status' => 'COMPLETED', 'conclusion' => 'SUCCESS', 'detailsUrl' => null]]]]]]]],
            'files' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => array_map(fn (string $path, string $state): array => ['path' => $path, 'viewerViewedState' => $state], array_keys($this->files), $this->files)],
            'reviewThreads' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => $threads],
            'reviews' => ['nodes' => $this->pending === null ? [] : [['id' => $this->pending['id'], 'body' => $this->pending['body'] ?? '']]],
            ...$this->pull,
        ];
    }
}
