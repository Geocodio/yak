<?php

namespace App\Channels\Sentry;

use App\Enums\BuiltInAutomation;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\Steps\SentryIssuesStep;
use App\Services\ObservationRecorder;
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
        private readonly SentryIssuesStep $step,
    ) {}

    public function sweep(Repository $repository): void
    {
        $policy = SentryPolicy::for($repository);

        if (! $repository->is_active || ! $policy->values['includeBacklog'] || ! $this->builtIns->allows(BuiltInAutomation::SentryIssues, $repository)
            || (string) config('yak.channels.sentry.auth_token') === '' || (string) config('yak.channels.sentry.org_slug') === '') {
            return;
        }

        $limit = $this->builtIns->sentryDailyLimit($repository);
        $remaining = $limit - $this->intake->startedToday($repository);
        $started = 0;
        $skipped = 0;

        try {
            foreach ($remaining > 0 ? $this->step->candidates($repository, $policy) : [] as [$projectSlug, $issue]) {
                $outcome = $this->start($repository, $projectSlug, $issue);

                if ($outcome === 'created') {
                    $started++;
                    $remaining--;
                } elseif (in_array($outcome, ['over_daily_limit', 'turned_off', 'no_account'], true)) {
                    $remaining = 0;
                } elseif (in_array($outcome, ['duplicate', 'rejected'], true)) {
                    $skipped++;
                }

                if ($remaining <= 0) {
                    break;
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
            metadata: ['started' => $started, 'skipped' => $skipped, 'dailyLimit' => $limit],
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
}
