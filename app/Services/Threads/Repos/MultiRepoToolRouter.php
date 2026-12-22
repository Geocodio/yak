<?php

namespace App\Services\Threads\Repos;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\RepositoryRole;
use App\Models\Thread;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\YakToolRouter;
use Illuminate\Validation\ValidationException;

/**
 * Serves `add_repository` and `set_merge_order` and passes every other tool to the router it wraps.
 */
class MultiRepoToolRouter implements YakToolRouter
{
    public function __construct(private readonly YakToolRouter $inner, private readonly AddRepository $add, private readonly MergeOrder $mergeOrder) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        if ($call->tool === 'set_merge_order') {
            return $this->setMergeOrder($thread, $call);
        }

        if ($call->tool !== 'add_repository') {
            return $this->inner->handle($thread, $call);
        }

        $role = RepositoryRole::tryFrom((string) ($call->input['role'] ?? 'changes'));
        $slug = (string) ($call->input['repo'] ?? '');

        if ($role === null) {
            return new YakToolResult(true, 'The role must be changes or context.');
        }

        $outcome = $this->add->add($thread, $slug, $role, trim((string) ($call->input['reason'] ?? '')));

        return match ($outcome->status) {
            'added' => new YakToolResult(false, "Added {$slug} at {$outcome->path} ({$role->value}). Use absolute paths between repositories." . ($role === RepositoryRole::Context ? ' It is for reading: edits there never get a pull request.' : '')),
            'promoted' => new YakToolResult(false, "{$slug} at {$outcome->path} now has the role changes. Commit your edits there; it gets its own pull request."),
            'duplicate' => new YakToolResult(false, "{$slug} is already in this thread at {$outcome->path}."),
            'setup_failed' => new YakToolResult(true, "Cloned {$slug} at {$outcome->path} but its setup failed: {$outcome->message}. Stop and ask the person how to proceed; do not continue in that repo."),
            'no_access' => new YakToolResult(true, (string) $outcome->message),
            default => new YakToolResult(true, (string) $outcome->message),
        };
    }

    private function setMergeOrder(Thread $thread, YakToolCall $call): YakToolResult
    {
        $rowIdsBySlug = $this->mergeOrder->forThread($thread)->mapWithKeys(fn ($row): array => [strtolower($row->repo) => $row->id]);
        $slugs = array_values(array_map('strval', (array) ($call->input['repos'] ?? [])));
        $rowIds = [];

        foreach ($slugs as $slug) {
            $rowId = $rowIdsBySlug->get(strtolower($slug));

            if ($rowId === null) {
                return new YakToolResult(true, "{$slug} has no pull request in this thread. Pull requests: " . $rowIdsBySlug->keys()->implode(', ') . '.');
            }

            $rowIds[] = $rowId;
        }

        try {
            $this->mergeOrder->set($thread, $rowIds);
        } catch (ValidationException $exception) {
            return new YakToolResult(true, $exception->getMessage() . ' Pull requests: ' . $rowIdsBySlug->keys()->implode(', ') . '.');
        }

        $canonical = $this->mergeOrder->forThread($thread)->pluck('repo', 'id');

        return new YakToolResult(false, 'Merge order set: ' . implode(', ', array_map(fn (int $rowId): string => $canonical[$rowId], $rowIds)) . '.');
    }
}
