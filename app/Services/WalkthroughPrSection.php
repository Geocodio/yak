<?php

namespace App\Services;

use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\PullRequestDescription\DescriptionSections;
use App\Support\TaskPageUrl;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the marker-delimited walkthrough block Yak owns inside a pull
 * request body. Everything between the two HTML comment markers is Yak's:
 * it is replaced wholesale on every update.
 */
final class WalkthroughPrSection
{
    public const string MARKER_START = '<!-- yak:' . PullRequestBodySections::WALKTHROUGH . ' -->';

    public const string MARKER_END = '<!-- /yak:' . PullRequestBodySections::WALKTHROUGH . ' -->';

    /**
     * The legacy unmarked section emitted by the old code: a heading plus
     * the single link-like line directly under it (a plain link, a
     * clickable thumbnail, the unavailable notice, or the pending notice).
     */
    public const string LEGACY_SECTION_PATTERN = '/\n*### Video walkthrough\s*\n\s*\n(?:- \[[^\]]+\]\([^)]+\)|\[!\[[^\]]*\]\([^)]+\)\]\([^)]+\)|_Video walkthrough unavailable[^\n]*_|_Rendering[^\n]*_)\n?/';

    /** The player page every signed-in member can open, whatever the thread's visibility. */
    public static function playerUrl(YakTask $task): string
    {
        return route('walkthroughs.show', $task);
    }

    /** The length of the task's newest rendered cut, 0 when no render recorded one. */
    public static function durationSeconds(YakTask $task): float
    {
        return (float) (VideoMetric::where('yak_task_id', $task->id)
            ->where('status', VideoMetric::STATUS_RENDERED)
            ->latest('id')->value('duration_seconds') ?? 0.0);
    }

    /** The poster, else the thumbnail of the task that owns the cut; null when neither exists. */
    public static function imageUrl(YakTask $cutOwner, ?string $posterUrl): ?string
    {
        $thumbnail = $cutOwner->artifacts()->thumbnail()->latest('id')->first();
        $url = $posterUrl ?? $thumbnail?->publicUrl() ?? $thumbnail?->signedUrl();

        return $url === '' ? null : $url;
    }

    /**
     * The walkthrough image linked to the player, the first tile of the screenshots block's media rows; null
     * when the walkthrough has no image.
     */
    public static function posterTile(YakTask $cutOwner, ?string $posterUrl, bool $isLinked = true): ?string
    {
        $url = self::imageUrl($cutOwner, $posterUrl);

        return $url === null
            ? null
            : DescriptionSections::picture(['light' => $url, 'dark' => null], self::label(self::durationSeconds($cutOwner)), $isLinked ? self::playerUrl($cutOwner) : null);
    }

    /**
     * The walkthrough block of a finished walkthrough, in a body with the media layout. The image is a tile of
     * the screenshots block, so this block is empty; without an image it is the plain link.
     */
    public static function readyFor(YakTask $cutOwner, ?string $posterUrl, bool $isPublic = false): string
    {
        return $isPublic || self::imageUrl($cutOwner, $posterUrl) !== null
            ? self::unavailable()
            : self::ready(null, self::playerUrl($cutOwner), self::durationSeconds($cutOwner));
    }

    public static function pending(): string
    {
        return self::wrap('_The walkthrough is rendering and will appear here._');
    }

    /** A failed render removes the content and keeps the markers. */
    public static function unavailable(): string
    {
        return self::wrap('');
    }

    /** The block of a body of an older shape: the thumbnail linked to the walkthrough player, or a plain link when there is no thumbnail. */
    public static function ready(?string $thumbnailUrl, string $playerUrl, float $durationSeconds): string
    {
        if ($thumbnailUrl !== null && $thumbnailUrl !== '') {
            return self::wrap('[![' . self::label($durationSeconds) . "]({$thumbnailUrl})]({$playerUrl})");
        }

        $length = self::timestamp($durationSeconds);

        return self::wrap('[Watch the walkthrough' . ($length === '' ? '' : " ({$length})") . "]({$playerUrl})");
    }

    /**
     * Read the task's `chapters` artifact and turn it into the chapter list
     * the thread page's walkthrough player shows, each entry deep-linking
     * the player at its start.
     *
     * @return array<int, array{title: string, startSeconds: float, url: string}>
     */
    public static function chaptersForTask(YakTask $task): array
    {
        $artifact = $task->artifacts()->role('chapters')->latest('id')->first();

        if ($artifact === null || ! Storage::disk('artifacts')->exists((string) $artifact->disk_path)) {
            return [];
        }

        $decoded = json_decode((string) Storage::disk('artifacts')->get((string) $artifact->disk_path), true);

        if (! is_array($decoded)) {
            return [];
        }

        return array_values(array_map(fn (array $chapter): array => [
            'title' => (string) ($chapter['title'] ?? ''),
            'startSeconds' => (float) ($chapter['startSeconds'] ?? 0),
            'url' => TaskPageUrl::for($task, null, ['t' => (int) round((float) ($chapter['startSeconds'] ?? 0))]) ?? '',
        ], array_filter($decoded, is_array(...))));
    }

    /**
     * Replace the marked block wholesale. A body of the structured shape without the block gets it right after
     * the description block (or the header block), where the builder places it, so the header stays first.
     * A body of the old shape, which has no header block, gets it at the top in place of the old unmarked
     * section, where the old code put it.
     */
    public static function replaceIn(string $body, string $section): string
    {
        if (PullRequestBodySections::has($body, PullRequestBodySections::WALKTHROUGH)) {
            return PullRequestBodySections::replace($body, PullRequestBodySections::WALKTHROUGH, $section);
        }

        if (PullRequestBodySections::has($body, PullRequestBodySections::HEADER)) {
            $anchor = PullRequestBodySections::endMarker(PullRequestBodySections::has($body, PullRequestBodySections::DESCRIPTION) ? PullRequestBodySections::DESCRIPTION : PullRequestBodySections::HEADER);
            $insertAt = (int) strpos($body, $anchor) + strlen($anchor);

            return substr($body, 0, $insertAt) . "\n\n{$section}" . substr($body, $insertAt);
        }

        $body = preg_replace(self::LEGACY_SECTION_PATTERN, "\n", $body, 1) ?? $body;

        return $section . "\n\n" . ltrim($body);
    }

    /** `84.0` => `1:24`; an empty string for 0, the length of a walkthrough that could not be measured. */
    public static function timestamp(float $seconds): string
    {
        $wholeSeconds = (int) floor($seconds);

        if ($wholeSeconds <= 0) {
            return '';
        }

        $minutes = intdiv($wholeSeconds, 60);
        $remainingSeconds = $wholeSeconds % 60;

        return sprintf('%d:%02d', $minutes, $remainingSeconds);
    }

    private static function label(float $durationSeconds): string
    {
        $length = self::timestamp($durationSeconds);

        return $length === '' ? 'Walkthrough' : "Walkthrough, {$length}";
    }

    private static function wrap(string $body): string
    {
        return PullRequestBodySections::wrap(PullRequestBodySections::WALKTHROUGH, $body);
    }
}
