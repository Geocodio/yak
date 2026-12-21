<?php

namespace App\Services\Automations\Steps;

use App\Channels\Sentry\Filter;
use App\Channels\Sentry\InputDriver;
use App\Channels\Sentry\SentryApiException;
use App\Channels\Sentry\SentryPolicy;
use App\Channels\Sentry\Service;
use App\DataTransferObjects\TaskDescription;
use App\Models\Repository;
use App\Models\YakTask;
use Closure;
use Generator;
use Illuminate\Http\Client\ConnectionException;

/**
 * The unresolved Sentry issues of the linked projects of a repository that pass its policy (level, event count and
 * window), most frequent first across the projects, minus the ones that code cannot fix or Yak already has a task for.
 * The threshold is the policy of the repository, which the Sentry settings change.
 */
class SentryIssuesStep implements CodeStep
{
    public function __construct(private readonly Service $sentry) {}

    public function name(): string
    {
        return 'sentry_issues';
    }

    public function label(): string
    {
        return 'Sentry issues over the threshold';
    }

    public function defaults(): array
    {
        return ['limit' => 5];
    }

    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array
    {
        $limit = max(1, (int) ($settings['limit'] ?? $this->defaults()['limit']));
        $items = [];

        try {
            foreach ($this->candidates($repository, SentryPolicy::for($repository)) as [$projectSlug, $issue]) {
                $description = $this->description($repository, $projectSlug, $issue);

                if ($description === null) {
                    continue;
                }

                $items[] = new WorkItem($description->externalId, $description->title, $description->metadata['sentry_issue_url'] ?: null, $description->metadata);

                if (count($items) >= $limit) {
                    break;
                }
            }
        } catch (SentryApiException|ConnectionException $exception) {
            $say("Could not read Sentry for {$repository->slug}: {$exception->getMessage()}");
        }

        return $items;
    }

    /**
     * The task of one candidate issue, with its latest stack trace, or null when code cannot fix it or Yak already
     * has a task for it. The backlog sweep starts its threads from this, so it skips what the step skips.
     *
     * @param  array<string, mixed>  $issue
     *
     * @throws SentryApiException|ConnectionException
     */
    public function description(Repository $repository, string $projectSlug, array $issue): ?TaskDescription
    {
        $issueId = (string) ($issue['id'] ?? '');

        if ($issueId === '' || Filter::rejectionReason((string) ($issue['culprit'] ?? ''), (string) ($issue['title'] ?? '')) !== null
            || YakTask::query()->where('external_id', $issueId)->where('repo', $repository->slug)->exists()) {
            return null;
        }

        return (new InputDriver)->fromIssue($issue, $this->sentry->latestEvent($issueId), $projectSlug);
    }

    /**
     * The issues of all linked projects of the repository, most frequent first. Each project is a lazy stream, so a
     * page is only read when its project has the most frequent issue left.
     *
     * @return Generator<int, array{0: string, 1: array<string, mixed>}>
     *
     * @throws SentryApiException|ConnectionException
     */
    public function candidates(Repository $repository, SentryPolicy $policy): Generator
    {
        $streams = $this->streams($repository, $policy);

        while (($next = $this->mostFrequent($streams)) !== null) {
            yield $next;
        }
    }

    /**
     * @return array<string, SentryIssueStream>
     */
    private function streams(Repository $repository, SentryPolicy $policy): array
    {
        $ids = collect($this->sentry->listProjects())->pluck('id', 'slug');
        $streams = [];

        foreach ($repository->sentry_projects ?? [] as $projectSlug) {
            if (($ids[$projectSlug] ?? '') !== '') {
                $generator = $this->issues((string) $ids[$projectSlug], $policy);
                $generator->current();
                $streams[$projectSlug] = new SentryIssueStream($generator);
            }
        }

        return $streams;
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function issues(string $projectId, SentryPolicy $policy): Generator
    {
        $cursor = null;

        do {
            $page = $this->sentry->listIssues($projectId, $policy, $cursor);
            yield from $page['issues'];
            $cursor = $page['next'];
        } while ($cursor !== null);
    }

    /**
     * Takes the issue with the highest count among the streams' next issues.
     *
     * @param  array<string, SentryIssueStream>  $streams
     * @return array{0: string, 1: array<string, mixed>}|null
     */
    private function mostFrequent(array $streams): ?array
    {
        $best = null;

        foreach ($streams as $projectSlug => $stream) {
            // The page after the last issue taken is only read when another issue is wanted.
            if ($stream->advance) {
                $stream->generator->next();
                $stream->advance = false;
            }

            if (! $stream->generator->valid()) {
                continue;
            }

            if ($best === null || (int) ($stream->generator->current()['count'] ?? 0) > (int) ($streams[$best]->generator->current()['count'] ?? 0)) {
                $best = $projectSlug;
            }
        }

        if ($best === null) {
            return null;
        }

        $issue = $streams[$best]->generator->current();
        $streams[$best]->advance = true;

        return [$best, $issue];
    }
}
