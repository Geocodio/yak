<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\ThreadRepository;
use Illuminate\Support\Collection;

/**
 * Pauses an automation whose pull requests keep being closed without a merge: by default 3 of its last 5 ended ones.
 * A person who closes a pull request as a duplicate counts against it too.
 */
class AutomationMergeRate
{
    public function __construct(private readonly Guardrails $guardrails, private readonly AutomationOutcomes $outcomes) {}

    /**
     * Looks at the automations whose threads own these rows, after the outcome of their pull requests was saved.
     *
     * @param  Collection<int, ThreadRepository>  $rows
     */
    public function checkAfterOutcome(Collection $rows): void
    {
        $automationIds = ThreadRepository::query()
            ->join('threads', 'threads.id', '=', 'thread_repositories.thread_id')
            ->join('automation_runs', 'automation_runs.id', '=', 'threads.started_by_run_id')
            ->whereIn('thread_repositories.id', $rows->pluck('id'))
            ->distinct()
            ->pluck('automation_runs.automation_id');

        foreach (Automation::query()->whereIn('id', $automationIds)->where('is_active', true)->get() as $automation) {
            $this->check($automation);
        }
    }

    public function check(Automation $automation): void
    {
        $limits = $this->guardrails->for($automation);
        $closed = (int) $limits['merge_rate_closed'];
        $window = (int) $limits['merge_rate_window'];

        if ($this->lastEnded($automation, $window)->filter(fn (string $state): bool => $state === 'closed')->count() >= $closed) {
            $this->outcomes->pause($automation, "{$closed} of its last {$window} pull requests were closed without a merge.");
        }
    }

    /**
     * The states, newest first, of the last pull requests of the automation that ended.
     *
     * @return Collection<int, string>
     */
    public function lastEnded(Automation $automation, int $window): Collection
    {
        return ThreadRepository::query()
            ->join('threads', 'threads.id', '=', 'thread_repositories.thread_id')
            ->join('automation_runs', 'automation_runs.id', '=', 'threads.started_by_run_id')
            ->where('automation_runs.automation_id', $automation->id)
            ->whereIn('thread_repositories.pull_request_state', ['merged', 'closed'])
            // A person who turned it back on gave it a fresh start: what ended before that no longer counts.
            ->when($automation->resumed_at !== null, fn ($query) => $query->where('thread_repositories.pull_request_closed_at', '>=', $automation->resumed_at))
            ->orderByDesc('thread_repositories.pull_request_closed_at')
            ->orderByDesc('thread_repositories.id')
            ->limit($window)
            ->pluck('thread_repositories.pull_request_state');
    }
}
