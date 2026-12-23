<?php

namespace App\Services\CoOwner;

use App\Enums\TaskMode;
use App\Models\YakTask;
use App\Support\PersonName;

/**
 * Decides whether a new task deserves an early hint that a co-owner may need
 * to approve the change. The hint fails open: any doubt means no warning.
 */
class EarlyWarning
{
    public function __construct(
        private CoOwnerGate $gate,
        private TaskRequester $requesters,
        private GitHubWriteAccess $writeAccess,
        private RiskAreaGuesser $guesser,
    ) {}

    /**
     * An empty list of areas means that every change of this person waits for a co-owner.
     *
     * @return array{areas: list<array{name: string, risk: string}>, repoName: string, fallbackName: ?string}|null
     */
    public function evaluate(YakTask $task): ?array
    {
        $repository = $task->repository;
        $settings = $repository?->settings();

        if ($repository === null
            || $settings === null
            || $task->parent_task_id !== null
            || $settings->coOwnerGateMode() !== 'enforce'
            || $this->gate->isExempt($task)
            || ($task->mode === TaskMode::Research && blank($task->branch_name))) {
            return null;
        }

        $requester = $this->requesters->for($task);
        if ($requester !== null && in_array($this->writeAccess->check($repository, $requester), ['write', 'error'], true)) {
            return null;
        }

        $concerns = $settings->concerns();
        $fallbackName = $repository->defaultResponsibleUser?->name;
        $warning = [
            'areas' => [],
            'repoName' => (string) $repository->github_full_name,
            'fallbackName' => $fallbackName === null ? null : PersonName::first($fallbackName),
        ];

        // Without a list of concerns the gate holds every change of this person, so there is nothing to guess.
        if ($concerns === null) {
            return $requester === null ? null : $warning;
        }

        $profileAreas = array_map(
            fn (array $concern): array => ['name' => $concern['name'], 'risk' => 'critical', 'rationale' => $concern['description']],
            $concerns,
        );

        $guessed = $this->guesser->guess((string) $task->description, $profileAreas);

        $areas = [];
        foreach ($profileAreas as $area) {
            if (in_array($area['name'], $guessed, true)) {
                $areas[] = ['name' => $area['name'], 'risk' => $area['risk']];
            }
        }

        if ($areas === []) {
            return null;
        }

        return [...$warning, 'areas' => $areas];
    }
}
