<?php

namespace App\Services\Threads\PullRequests;

use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use Illuminate\Database\Eloquent\Collection;

/**
 * Writes the sibling block into the body of an open pull request. Ended pull
 * requests keep the body they had.
 */
class SiblingBlockPublisher
{
    public function __construct(
        private readonly SiblingBlock $block,
        private readonly MergeOrder $mergeOrder,
        private readonly PullRequestBodyUpdater $updater,
    ) {}

    /**
     * The open pull requests that carry the block: those of the whole family, which is what the block lists.
     *
     * @return Collection<int, ThreadRepository>
     */
    public function openRows(Thread $thread): Collection
    {
        return $this->mergeOrder->forStack($thread)
            ->filter(fn (ThreadRepository $row): bool => $row->pull_request_state === 'open' && $row->pull_request_number !== null)
            ->values();
    }

    public function publish(ThreadRepository $row): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->findOrFail($row->thread_id);
        $text = $this->block->render($thread, $row);

        if ($text === null) {
            // A public pull request keeps no block that lists pull requests it may no longer show.
            if (Repository::isPublicByName($row->repo)) {
                $this->updater->setSections(Repository::githubNameFor($row->repo), (int) $row->pull_request_number, [
                    PullRequestBodySections::SIBLINGS => PullRequestBodySections::wrap(PullRequestBodySections::SIBLINGS, ''),
                ]);
            }

            return;
        }

        $this->updater->setOrAppendSection(
            Repository::githubNameFor($row->repo),
            (int) $row->pull_request_number,
            PullRequestBodySections::SIBLINGS,
            PullRequestBodySections::wrap(PullRequestBodySections::SIBLINGS, $text),
        );
    }
}
