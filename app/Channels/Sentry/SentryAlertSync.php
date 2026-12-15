<?php

namespace App\Channels\Sentry;

use App\Enums\BuiltInAutomation;
use App\Models\Repository;
use App\Models\SentryAlert;
use App\Services\Automations\BuiltInAutomations;
use App\Services\ObservationRecorder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;

/**
 * Keeps one Sentry alert per linked project, so nobody sets alerts up in Sentry by hand. The alert calls Yak's
 * integration when an issue passes the repository's policy. A repository where the job is off, or that is inactive,
 * keeps no alerts.
 */
class SentryAlertSync
{
    public function __construct(private readonly Service $sentry, private readonly BuiltInAutomations $builtIns) {}

    public function sync(Repository $repository): void
    {
        $wanted = $this->builtIns->allows(BuiltInAutomation::SentryIssues, $repository) && $repository->is_active
            ? array_values($repository->sentry_projects ?? [])
            : [];

        if (! $this->sentry->canSyncAlerts()) {
            $this->markDisabled($repository, $wanted);

            return;
        }

        $failed = false;

        foreach ($repository->sentryAlerts()->whereNotIn('project_slug', $wanted)->get() as $alert) {
            $failed = ! $this->remove($alert) || $failed;
        }

        $policy = SentryPolicy::for($repository);

        foreach ($wanted as $projectSlug) {
            $failed = ! $this->upsert($repository, $projectSlug, $policy) || $failed;
        }

        if (! $failed) {
            $this->replaceHandMadeAlerts();
        }
    }

    /**
     * @param  list<string>  $wanted
     */
    private function markDisabled(Repository $repository, array $wanted): void
    {
        $repository->sentryAlerts()->whereNotIn('project_slug', $wanted)->where('workflow_id', null)->delete();

        foreach ($wanted as $projectSlug) {
            SentryAlert::query()->updateOrCreate(['project_slug' => $projectSlug], [
                'repository_id' => $repository->id,
                'status' => 'disabled',
                'error' => 'Alerts are off until YAK_SENTRY_APP_SLUG, the Sentry token and the organization are set.',
            ]);
        }
    }

    private function upsert(Repository $repository, string $projectSlug, SentryPolicy $policy): bool
    {
        $alert = SentryAlert::query()->firstOrNew(['project_slug' => $projectSlug]);
        $snapshot = $policy->values + ['appSlug' => $this->sentry->appSlug()];

        if ($alert->exists && $alert->repository_id === $repository->id && $alert->status === 'active' && $alert->workflow_id !== null && $alert->synced_policy === $snapshot) {
            return true;
        }

        $alert->repository_id = $repository->id;

        try {
            $body = $this->sentry->workflowBody($this->sentry->issueStreamDetectorId($projectSlug), $policy);
            $workflowId = $alert->workflow_id;

            if ($workflowId !== null) {
                try {
                    $this->sentry->updateWorkflow($workflowId, $body);
                } catch (SentryApiException $exception) {
                    // The alert was deleted in Sentry: make it again.
                    $workflowId = $exception->getCode() === 404 ? null : throw $exception;
                }
            }

            $alert->fill([
                'workflow_id' => $workflowId ?? $this->sentry->createWorkflow($body),
                'status' => 'active',
                'error' => null,
                'synced_policy' => $snapshot,
                'synced_at' => now(),
            ])->save();

            return true;
        } catch (SentryApiException|ConnectionException $exception) {
            Log::warning('Sentry alert sync failed', ['project' => $projectSlug, 'error' => $exception->getMessage()]);
            $alert->fill(['status' => 'failed', 'error' => $exception->getMessage()])->save();

            return false;
        }
    }

    private function remove(SentryAlert $alert): bool
    {
        try {
            if ($alert->workflow_id !== null) {
                $this->sentry->deleteWorkflow($alert->workflow_id);
            }

            $alert->delete();

            return true;
        } catch (SentryApiException|ConnectionException $exception) {
            Log::warning('Sentry alert removal failed', ['project' => $alert->project_slug, 'error' => $exception->getMessage()]);
            $alert->update(['status' => 'failed', 'error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * Deletes the alerts that call Yak's integration and that Yak did not make, once Yak's own alerts stand in for them.
     */
    private function replaceHandMadeAlerts(): void
    {
        if (! SentryAlert::query()->where('status', 'active')->exists()) {
            return;
        }

        try {
            $workflows = $this->sentry->listWorkflows();
            $ownIds = SentryAlert::query()->whereNotNull('workflow_id')->pluck('workflow_id')->all();

            foreach ($workflows as $workflow) {
                if (! in_array($this->sentry->appSlug(), $workflow['targets'], true) || in_array($workflow['id'], $ownIds, true)) {
                    continue;
                }

                $this->sentry->deleteWorkflow($workflow['id']);

                ObservationRecorder::acted(
                    source: 'sentry',
                    kind: 'sentry.alert_replaced',
                    summary: "Deleted the Sentry alert \"{$workflow['name']}\" (id {$workflow['id']}). It sent issues to Yak's integration, and Yak now keeps its own alert for each linked project.",
                    subject: $workflow['id'],
                    metadata: ['name' => $workflow['name'], 'workflowId' => $workflow['id']],
                );
            }
        } catch (SentryApiException|ConnectionException $exception) {
            Log::warning('Sentry alert replacement failed', ['error' => $exception->getMessage()]);
        }
    }
}
