<?php

namespace App\Services;

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use Illuminate\Support\Facades\Cache;

/**
 * Edits Yak's marked sections of an existing PR's body on GitHub: the
 * walkthrough once its render finishes or fails, the sections a sync or a
 * follow-up rebuilds, the blocks a follow-up inserts, and the whole body a
 * backfill rewrites. Every read-replace-write runs inside one lock per PR,
 * and nothing outside the markers is touched except by a full rewrite.
 */
class PullRequestBodyUpdater
{
    public function __construct(public GitHubAppService $github) {}

    /**
     * Yak owns everything between the walkthrough markers and rewrites it
     * wholesale.
     */
    public function setWalkthroughSection(string $repoFullName, int $prNumber, string $section): void
    {
        $this->withBodyLock($repoFullName, $prNumber, function () use ($repoFullName, $prNumber, $section): void {
            $installationId = (int) config('yak.channels.github.installation_id');

            $pr = $this->github->getPullRequest($installationId, $repoFullName, $prNumber);
            $body = (string) ($pr['body'] ?? '');

            $updated = WalkthroughPrSection::replaceIn($body, $section);

            if ($updated === $body) {
                return;
            }

            $this->github->updatePullRequest($installationId, $repoFullName, $prNumber, ['body' => $updated]);
        });
    }

    /**
     * Replace several of Yak's marked sections in one read and one write.
     * A section whose markers are missing from the body is skipped, so a
     * PR opened before the markers existed is never rewritten.
     *
     * @param  array<string, string>  $sections  section name => already-wrapped block
     * @return array<int, string> the names of the sections actually replaced
     */
    public function setSections(string $repoFullName, int $prNumber, array $sections): array
    {
        return $this->setSectionsUsing($repoFullName, $prNumber, fn (): array => $sections);
    }

    /**
     * Like `setSections`, but the sections are built from the live body
     * inside the body lock, so content the builder keeps from the body is
     * never older than the write that carries it.
     *
     * @param  \Closure(string): array<string, string>  $sections  receives the live body, returns section name => already-wrapped block
     * @return array<int, string> the names of the sections actually replaced
     */
    public function setSectionsUsing(string $repoFullName, int $prNumber, \Closure $sections): array
    {
        return $this->withBodyLock($repoFullName, $prNumber, function () use ($repoFullName, $prNumber, $sections): array {
            $installationId = (int) config('yak.channels.github.installation_id');

            $pr = $this->github->getPullRequest($installationId, $repoFullName, $prNumber);
            $body = (string) ($pr['body'] ?? '');
            $updated = $body;
            $applied = [];

            foreach ($sections($body) as $name => $section) {
                $next = PullRequestBodySections::replaceMediaBlock($updated, $name, $section);

                if ($next !== $updated) {
                    $applied[] = $name;
                }

                $updated = $next;
            }

            if ($updated === $body) {
                return [];
            }

            $this->github->updatePullRequest($installationId, $repoFullName, $prNumber, ['body' => $updated]);

            return $applied;
        });
    }

    /**
     * Rewrites the whole pull request inside the body lock. `$rewrite` receives the live pull request and
     * returns the fields to patch, or null to write nothing.
     *
     * @param  \Closure(array<string, mixed>): ?array<string, mixed>  $rewrite
     * @return bool whether a patch was sent
     */
    public function rewriteUsing(string $repoFullName, int $prNumber, \Closure $rewrite): bool
    {
        return $this->withBodyLock($repoFullName, $prNumber, function () use ($repoFullName, $prNumber, $rewrite): bool {
            $installationId = (int) config('yak.channels.github.installation_id');
            $fields = $rewrite($this->github->getPullRequest($installationId, $repoFullName, $prNumber));

            if ($fields === null || $fields === []) {
                return false;
            }

            $this->github->updatePullRequest($installationId, $repoFullName, $prNumber, $fields);

            return true;
        });
    }

    /**
     * Replace one owned section, or append it once when the body has no
     * markers for it (a PR opened before the section existed).
     */
    public function setOrAppendSection(string $repoFullName, int $prNumber, string $name, string $section): void
    {
        $this->withBodyLock($repoFullName, $prNumber, function () use ($repoFullName, $prNumber, $name, $section): void {
            $installationId = (int) config('yak.channels.github.installation_id');

            $body = (string) ($this->github->getPullRequest($installationId, $repoFullName, $prNumber)['body'] ?? '');
            $updated = PullRequestBodySections::has($body, $name)
                ? PullRequestBodySections::replace($body, $name, $section)
                : rtrim($body) . "\n\n{$section}";

            if ($updated !== $body) {
                $this->github->updatePullRequest($installationId, $repoFullName, $prNumber, ['body' => $updated]);
            }
        });
    }

    /**
     * Insert a section that has no markers of its own yet, right before
     * another owned section's start marker. Used when a follow-up captures
     * screenshots for a PR that was originally opened without any: the
     * screenshots markers don't exist, so `setSections` would skip it, but
     * the PR does have a description block to anchor the insert to, and the
     * body order keeps the screenshots ahead of the description.
     *
     * A legacy PR with no `$beforeName` markers, and a PR that already has
     * `$name` markers, are both left untouched.
     */
    public function insertSectionBefore(string $repoFullName, int $prNumber, string $beforeName, string $name, string $section): bool
    {
        return $this->withBodyLock($repoFullName, $prNumber, function () use ($repoFullName, $prNumber, $beforeName, $name, $section): bool {
            $installationId = (int) config('yak.channels.github.installation_id');

            $pr = $this->github->getPullRequest($installationId, $repoFullName, $prNumber);
            $body = (string) ($pr['body'] ?? '');

            if (PullRequestBodySections::has($body, $name) || ! PullRequestBodySections::has($body, $beforeName)) {
                return false;
            }

            $marker = PullRequestBodySections::startMarker($beforeName);
            $insertAt = strpos($body, $marker);

            if ($insertAt === false) {
                return false;
            }

            $updated = substr($body, 0, $insertAt) . "{$section}\n\n" . substr($body, $insertAt);

            $this->github->updatePullRequest($installationId, $repoFullName, $prNumber, ['body' => $updated]);

            return true;
        });
    }

    /**
     * Publish the finished walkthrough of `$task` into a body. A body with the media layout gets both media
     * blocks from the builder in one write, the poster being the first tile of the screenshots block; a body
     * of an older shape gets the thumbnail link in the walkthrough block, as before. Nothing is written, and no
     * screenshot link is issued, once the pull request is merged or closed.
     */
    public function setWalkthroughMedia(string $repoFullName, int $prNumber, YakTask $task, ?string $imageUrl, float $durationSeconds): void
    {
        if (! $task->conversationHasOpenPullRequest()) {
            return;
        }

        $this->setMediaBlocks(
            $repoFullName,
            $prNumber,
            // The tile and the player link belong to the same task, so the image is used only when `$task` owns the cut the blocks show.
            fn (): array => app(PullRequestBodyBuilder::class)->mediaBlocks($task, app(ChainMediaResolver::class)->newestWithRole($task, 'cut')?->is($task) === true ? $imageUrl : null),
            Repository::isPublicByName($repoFullName) ? WalkthroughPrSection::unavailable() : WalkthroughPrSection::ready($imageUrl, WalkthroughPrSection::playerUrl($task), $durationSeconds),
        );
    }

    /**
     * Empty the walkthrough section so a PR never keeps a "rendering"
     * placeholder after the render has failed for good. With the media layout the screenshots block is
     * written in the same update. Nothing is written once the pull request is merged or closed.
     */
    public function setWalkthroughUnavailable(string $repoFullName, int $prNumber, ?YakTask $task = null): void
    {
        if ($task !== null && ! $task->conversationHasOpenPullRequest()) {
            return;
        }

        $unavailable = WalkthroughPrSection::unavailable();

        $this->setMediaBlocks(
            $repoFullName,
            $prNumber,
            fn (): array => $task === null ? [] : [...app(PullRequestBodyBuilder::class)->mediaBlocks($task), PullRequestBodySections::WALKTHROUGH => $unavailable],
            $unavailable,
        );
    }

    /**
     * @param  \Closure(): array<string, string>  $mediaBlocks  section name => wrapped block, used when the body has the media layout
     * @param  string  $legacyWalkthrough  the walkthrough block for a body of an older shape
     */
    private function setMediaBlocks(string $repoFullName, int $prNumber, \Closure $mediaBlocks, string $legacyWalkthrough): void
    {
        $this->withBodyLock($repoFullName, $prNumber, function () use ($repoFullName, $prNumber, $mediaBlocks, $legacyWalkthrough): void {
            $installationId = (int) config('yak.channels.github.installation_id');

            $body = (string) ($this->github->getPullRequest($installationId, $repoFullName, $prNumber)['body'] ?? '');
            $blocks = PullRequestBodySections::hasMediaLayout($body) ? $mediaBlocks() : [];
            $updated = $body;

            if ($blocks === []) {
                $updated = WalkthroughPrSection::replaceIn($body, $legacyWalkthrough);
            }

            foreach ($blocks as $name => $block) {
                $updated = PullRequestBodySections::replaceMediaBlock($updated, $name, $block);
            }

            if ($updated !== $body) {
                $this->github->updatePullRequest($installationId, $repoFullName, $prNumber, ['body' => $updated]);
            }
        });
    }

    /**
     * Serializes every read-replace-write against the same PR body behind
     * one lock key, so `RenderWalkthroughJob` and `CreatePullRequestJob`
     * (or two calls from either) never race a GET/PATCH pair against each
     * other and drop one side's edit.
     *
     * @template TReturn
     *
     * @param  \Closure(): TReturn  $callback
     * @return TReturn
     */
    private function withBodyLock(string $repoFullName, int $prNumber, \Closure $callback): mixed
    {
        return Cache::lock("pr-body:{$repoFullName}#{$prNumber}", 10)->block(5, $callback);
    }
}
