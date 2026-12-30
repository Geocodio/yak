<?php

namespace App\Services\Threads\Reviews;

use App\Channels\GitHub\AppService;
use App\Models\PrReviewFinding;

/**
 * Closes a finding that a person or Yak decided not to fix, together with the earlier findings that raised the same
 * problem. The caller answers the review thread of the finding itself.
 */
class WontFixFinding
{
    public function __construct(private readonly AppService $github) {}

    /**
     * @param  string|null  $sha  the commit whose lines the answer holds for; null when nobody knows it
     */
    public function close(PrReviewFinding $finding, int $installationId, string $repoFullName, ?string $sha): void
    {
        $earlier = PrReviewFinding::query()->with('comment')->findMany(PrReviewFinding::earlierIds($finding->id, PrReviewFinding::repeatsOf($finding->pr_url)))
            ->filter(fn (PrReviewFinding $earlier): bool => $earlier->isOpen());
        $commentIds = array_values($earlier->map(fn (PrReviewFinding $earlier): ?int => $earlier->comment?->github_comment_id)->filter()->map(fn (mixed $id): int => (int) $id)->all());

        // The finding itself closes last: while it is open, the page shows the problem once.
        foreach ([...$earlier, $finding] as $settled) {
            $content = $sha === null ? null : rescue(fn (): ?string => $this->github->getFileContents($installationId, $repoFullName, $settled->file_path, $sha), null, false);
            $content === null ? $settled->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]) : $settled->markWontFix($content);
            // An open comment holds Yak's approval, also when the file could not be read.
            $settled->comment?->update(['resolution_status' => PrReviewFinding::STATUS_WONT_FIX]);
        }

        $this->github->resolveReviewThreadsOf($installationId, $repoFullName, $finding->pr_number, $commentIds);
    }
}
