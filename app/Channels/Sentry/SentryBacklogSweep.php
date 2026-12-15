<?php

namespace App\Channels\Sentry;

use App\Enums\BuiltInAutomation;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\ObservationRecorder;
use Generator;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Starts threads for the unresolved issues that a linked project already has, most frequent first across all the
 * projects of a repository, until today's limit is used up.
 */
class SentryBacklogSweep
{
    public function __construct(
        private readonly Service $sentry,
        private readonly SentryIssueIntake $intake,
        private readonly BuiltInAutomations $builtIns,
    ) {}

    public function sweep(Repository $repository): void
    {
        $policy = SentryPolicy::for($repository);

        if (! $repository->is_active || ! $policy->values['includeBacklog'] || ! $this->builtIns->allows(BuiltInAutomation::SentryIssues, $repository)
            || (string) config('yak.channels.sentry.auth_token') === '' || (string) config('yak.channels.sentry.org_slug') === '') {
            return;
        }

        $remaining = $policy->values['dailyLimit'] - $this->intake->startedToday($repository);
        $started = 0;
        $skipped = 0;

        try {
            $streams = $remaining > 0 ? $this->streams($repository, $policy) : [];

            while ($remaining > 0 && ($next = $this->mostFrequent($streams)) !== null) {
                $outcome = $this->start($repository, $next[0], $next[1]);

                if ($outcome === 'created') {
                    $started++;
                    $remaining--;
                } elseif (in_array($outcome, ['over_daily_limit', 'turned_off'], true)) {
                    $remaining = 0;
                } elseif (in_array($outcome, ['duplicate', 'rejected'], true)) {
                    $skipped++;
                }
            }
        } catch (SentryApiException|ConnectionException $exception) {
            Log::warning('Sentry backlog sweep failed', ['repo' => $repository->slug, 'error' => $exception->getMessage()]);
        }

        ObservationRecorder::acted(
            source: 'sentry',
            kind: 'sentry.backlog_swept',
            summary: $started > 0
                ? "Checked the Sentry backlog of {$repository->slug} and started {$started} " . ($started === 1 ? 'thread' : 'threads') . ($remaining <= 0 ? '. The daily limit is used up, so the rest waits for the next day.' : '.')
                : "Checked the Sentry backlog of {$repository->slug} and started no threads.",
            repo: $repository->slug,
            metadata: ['started' => $started, 'skipped' => $skipped, 'dailyLimit' => $policy->values['dailyLimit']],
        );
    }

    /**
     * Filtered and already covered issues are skipped without an observation of their own, so a daily run does not repeat them.
     *
     * @param  array<string, mixed>  $issue
     */
    private function start(Repository $repository, string $projectSlug, array $issue): string
    {
        $issueId = (string) ($issue['id'] ?? '');

        if ($issueId === '' || YakTask::query()->where('external_id', $issueId)->where('repo', $repository->slug)->exists()) {
            return 'duplicate';
        }

        $rejection = Filter::rejectionReason((string) ($issue['culprit'] ?? ''), (string) ($issue['title'] ?? ''));

        if ($rejection !== null) {
            return 'rejected';
        }

        $description = (new InputDriver)->fromIssue($issue, $this->sentry->latestEvent($issueId), $projectSlug);

        return $this->intake->handle($description, $repository)->outcome;
    }

    /**
     * One lazy stream of issues per linked project, so a page is only read when its project has the most frequent issue.
     *
     * @return array<string, IssueStream>
     */
    private function streams(Repository $repository, SentryPolicy $policy): array
    {
        $ids = collect($this->sentry->listProjects())->pluck('id', 'slug');
        $streams = [];

        foreach ($repository->sentry_projects ?? [] as $projectSlug) {
            if (($ids[$projectSlug] ?? '') !== '') {
                $generator = $this->issues((string) $ids[$projectSlug], $policy);
                $generator->current();
                $streams[$projectSlug] = new IssueStream($generator);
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
     * @param  array<string, IssueStream>  $streams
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

/**
 * The issues of one project as a lazy stream. `advance` is set once an issue is taken, so the page after it is only read when another issue is wanted.
 */
final class IssueStream
{
    public bool $advance = false;

    /**
     * @param  Generator<int, array<string, mixed>>  $generator
     */
    public function __construct(public readonly Generator $generator) {}
}
