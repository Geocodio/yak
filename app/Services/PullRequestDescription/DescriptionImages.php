<?php

namespace App\Services\PullRequestDescription;

use App\DataTransferObjects\PullRequestChangeReport;
use App\DataTransferObjects\PullRequestRiskReport;
use App\Models\Artifact;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\WalkthroughPrSection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Renders the images of a pull request description and keeps them as
 * `pr-image` artifacts, which have permanent public URLs. An image is
 * rendered once per kind and commit; later calls return the stored one.
 * A failed render yields null and the description simply goes without it.
 */
class DescriptionImages
{
    public const string ROLE = 'pr-image';

    /** @var array<string, string> */
    private const array COMPOSITIONS = ['header' => 'PrHeaderCard', 'banner' => 'PrHeaderBanner', 'poster' => 'PrPoster', 'risk' => 'PrRiskMap', 'changes' => 'PrFilesMap', 'verdict' => 'PrVerdictCard'];

    private const int MINIMUM_FILES_FOR_CHANGES_MAP = 8;

    private const int MAXIMUM_AREAS = 3;

    /** @var list<string> */
    private const array MAPPED_RISK_LEVELS = ['critical', 'high', 'unknown', 'medium'];

    public function __construct(private readonly ImageRenderer $renderer) {}

    /**
     * The header images, stored under `$task` and describing the root task of its chain: the slim banner as
     * `light` and `dark`, and the taller card, which narrow screens show, as `narrow`. When only the card
     * renders it is returned as `light` and `dark` with `narrow` null and `isCard` true; when neither renders
     * the result is null. When a render fails with the starter's avatar, the missing images are tried once more
     * without it, so they show the initials. With `$render` false the images are only looked up.
     *
     * @return array{light: string, dark: ?string, narrow: array{light: string, dark: ?string}|null, isCard: bool}|null
     */
    public function header(YakTask $task, bool $render = true): ?array
    {
        try {
            $card = DescriptionSections::headerCardText($task);

            if ($card === null) {
                return null;
            }

            $words = preg_split('/\s+/', $card['title'], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $initials = $card['isPerson'] && $words !== []
                ? mb_strtoupper(mb_substr($words[0], 0, 1) . (count($words) > 1 ? mb_substr($words[array_key_last($words)], 0, 1) : ''))
                : null;
            $avatarUrl = $card['isPerson'] ? self::httpsUrlOrNull($task->rootTask()->author?->avatar_url) : null;
            $draw = function (?string $avatarUrl) use ($task, $card, $initials, $render): ?array {
                $props = [
                    'title' => $card['title'],
                    'subtitle' => $card['subtitle'],
                    'avatarUrl' => $avatarUrl,
                    'initials' => $initials,
                    'icon' => $card['icon'],
                    'mascot' => 'mascot.png',
                ];
                $staged = ['mascot.png' => public_path('mascot.png')];
                $banner = $this->images($task, 'banner', null, $props, $staged, render: $render);
                $narrow = $this->images($task, 'header', null, $props, $staged, render: $render);

                return match (true) {
                    $banner !== null => [...$banner, 'narrow' => $narrow, 'isCard' => false],
                    $narrow !== null => [...$narrow, 'narrow' => null, 'isCard' => true],
                    default => null,
                };
            };
            $images = $draw($avatarUrl);

            if ($avatarUrl === null || ! $render || ($images !== null && ! $images['isCard'] && $images['narrow'] !== null)) {
                return $images;
            }

            return $draw(null) ?? $images;
        } catch (Throwable $e) {
            return $this->failed($task, 'header', $e);
        }
    }

    /** The headless browser fetches this address while rendering, so only https with a host is allowed. */
    private static function httpsUrlOrNull(?string $url): ?string
    {
        $parts = parse_url((string) $url);

        return is_array($parts) && ($parts['scheme'] ?? null) === 'https' && ($parts['host'] ?? '') !== '' ? $url : null;
    }

    /**
     * The poster already drawn for the task's newest cut, or null. Never renders, so building a body stays fast.
     *
     * @return array{light: string, dark: ?string}|null
     */
    public function existingPoster(YakTask $task): ?array
    {
        $cut = $task->artifacts()->cut()->latest('id')->first();
        $poster = $cut === null ? null : $this->existing($task, 'poster', 'light', self::posterKey($cut));

        return $poster === null ? null : ['light' => (string) $poster->publicUrl(), 'dark' => null];
    }

    /**
     * The walkthrough poster, a single image drawn over the newest thumbnail. Each cut gets its own poster,
     * and the posters of older cuts are kept.
     *
     * @return array{light: string, dark: ?string}|null
     */
    public function poster(YakTask $task): ?array
    {
        try {
            $cut = $task->artifacts()->cut()->latest('id')->first();
            $thumbnail = $task->artifacts()->thumbnail()->latest('id')->first();

            if ($cut === null || $thumbnail === null) {
                return null;
            }

            $duration = (float) (VideoMetric::where('yak_task_id', $task->id)
                ->where('status', VideoMetric::STATUS_RENDERED)
                ->latest('id')->value('duration_seconds') ?? 0.0);

            $frameName = 'frame.' . (strtolower(pathinfo((string) $thumbnail->filename, PATHINFO_EXTENSION)) ?: 'png');

            return $this->images($task, 'poster', self::posterKey($cut), [
                'frame' => $frameName,
                'duration' => WalkthroughPrSection::timestamp($duration),
            ], [$frameName => Storage::disk('artifacts')->path((string) $thumbnail->disk_path)], withDark: false);
        } catch (Throwable $e) {
            return $this->failed($task, 'poster', $e);
        }
    }

    /** The poster is stored per cut, the way the maps are stored per commit. */
    private static function posterKey(Artifact $cut): string
    {
        return "cut{$cut->id}";
    }

    /**
     * With `$render` false the map is only looked up.
     *
     * @return array{light: string, dark: ?string}|null
     */
    public function risk(YakTask $task, string $headSha, PullRequestRiskReport $report, bool $render = true): ?array
    {
        if ($report->status !== 'profiled' || ! in_array($report->level, self::MAPPED_RISK_LEVELS, strict: true)) {
            return null;
        }

        return $this->images($task, 'risk', $headSha, [
            'level' => $report->level,
            'attentionFiles' => count($report->attentionFiles()),
            'fileCount' => $report->fileCount,
            'levels' => $report->levels,
            'areas' => array_slice($report->attentionAreas, 0, self::MAXIMUM_AREAS),
            'moreAreas' => max(0, count($report->attentionAreas) - self::MAXIMUM_AREAS),
        ], render: $render);
    }

    /**
     * With `$render` false the map is only looked up.
     *
     * @return array{light: string, dark: ?string}|null
     */
    public function changes(YakTask $task, string $headSha, PullRequestChangeReport $report, bool $render = true): ?array
    {
        if ($report->fileCount < self::MINIMUM_FILES_FOR_CHANGES_MAP) {
            return null;
        }

        return $this->images($task, 'changes', $headSha, [
            'fileCount' => $report->fileCount,
            'additions' => $report->additions,
            'deletions' => $report->deletions,
            'kinds' => array_map(fn (array $kind): array => [
                'label' => $kind['kind']->label(),
                'files' => $kind['files'],
                'additions' => $kind['additions'],
                'lines' => $kind['additions'] + $kind['deletions'],
            ], $report->kinds),
        ], render: $render);
    }

    /**
     * The verdict card of a review, stored under `$key` (`first` or `deep` and the short commit), so each
     * review keeps the card of the commit it reviewed. With `$render` false the card is only looked up.
     *
     * @param  array<string, mixed>  $props  the card's props, without the theme
     * @return array{light: string, dark: ?string}|null
     */
    public function verdict(YakTask $task, string $key, array $props, bool $render = true): ?array
    {
        return $this->images($task, 'verdict', $key, $props, render: $render);
    }

    /**
     * The stored image, rendered first when it is missing and `$render` is true; null when it is missing and
     * `$render` is false.
     *
     * @param  array<string, mixed>  $props  without the theme
     * @param  array<string, string>  $stagedFiles
     * @return array{light: string, dark: ?string}|null
     */
    private function images(YakTask $task, string $kind, ?string $version, array $props, array $stagedFiles = [], bool $withDark = true, bool $render = true): ?array
    {
        try {
            $urls = [];

            foreach ($withDark ? ['light', 'dark'] : ['light'] as $theme) {
                $artifact = $this->existing($task, $kind, $theme, $version)
                    ?? ($render ? $this->renderAndStore($task, $kind, $theme, $version, $props, $stagedFiles) : null);

                if ($artifact === null) {
                    return null;
                }

                $urls[$theme] = (string) $artifact->publicUrl();
            }

            return ['light' => $urls['light'], 'dark' => $urls['dark'] ?? null];
        } catch (Throwable $e) {
            return $this->failed($task, $kind, $e);
        }
    }

    private function filename(string $kind, string $theme, ?string $version): string
    {
        // A verdict key is short already and ends with the commit, so it is kept whole.
        $suffix = match (true) {
            $version === null => 'static',
            $kind === 'verdict' => $version,
            default => substr($version, 0, 12),
        };

        return "{$kind}-{$theme}-{$suffix}.png";
    }

    private function existing(YakTask $task, string $kind, string $theme, ?string $version): ?Artifact
    {
        return $task->artifacts()->role(self::ROLE)->where('filename', $this->filename($kind, $theme, $version))->latest('id')->first();
    }

    /**
     * @param  array<string, mixed>  $props
     * @param  array<string, string>  $stagedFiles
     */
    private function renderAndStore(YakTask $task, string $kind, string $theme, ?string $version, array $props, array $stagedFiles): Artifact
    {
        $filename = $this->filename($kind, $theme, $version);
        $diskPath = "{$task->id}/{$filename}";
        $png = $this->renderer->render(self::COMPOSITIONS[$kind], ['theme' => $theme, ...$props], $stagedFiles);

        try {
            $contents = file_get_contents($png);

            if ($contents === false) {
                throw new \RuntimeException("cannot read rendered image {$png}");
            }

            Storage::disk('artifacts')->put($diskPath, $contents);
        } finally {
            @unlink($png);
        }

        return Artifact::create([
            'yak_task_id' => $task->id,
            'role' => self::ROLE,
            'type' => 'image',
            'filename' => $filename,
            'disk_path' => $diskPath,
            'size_bytes' => strlen($contents),
        ]);
    }

    private function failed(YakTask $task, string $kind, Throwable $e): null
    {
        Log::channel('yak')->warning('DescriptionImages: image render failed', [
            'task_id' => $task->id,
            'kind' => $kind,
            'error' => $e->getMessage(),
        ]);

        return null;
    }
}
