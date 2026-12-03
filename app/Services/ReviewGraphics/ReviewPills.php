<?php

namespace App\Services\ReviewGraphics;

use App\Services\PullRequestDescription\ImageRenderer;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The small line pills the findings table links. A pill carries a kind and a
 * line label only, so it belongs to no task and shows nothing about a pull
 * request. Pills are plain files on the artifacts disk.
 */
class ReviewPills
{
    public const KINDS = ['blocks', 'should_fix', 'nit', 'question'];

    private const TIME_LIMIT_SECONDS = 60;

    public function __construct(private ImageRenderer $renderer) {}

    public static function isValid(string $kind, string $label): bool
    {
        return in_array($kind, self::KINDS, true) && preg_match('/^L[0-9]{1,6}$/', $label) === 1;
    }

    public static function url(string $kind, string $label): string
    {
        return route('review-pills.show', [$kind, $label]);
    }

    public static function path(string $kind, string $label): string
    {
        return "review-pills/{$kind}-{$label}.png";
    }

    /**
     * Draws every missing pill. True only when each one exists afterwards.
     *
     * @param  list<array{0: string, 1: string}>  $pills  kind and label pairs
     */
    public function ensure(array $pills): bool
    {
        foreach ($pills as [$kind, $label]) {
            if (! self::isValid($kind, $label)) {
                return false;
            }
        }

        $disk = Storage::disk('artifacts');
        $deadline = microtime(true) + self::TIME_LIMIT_SECONDS;
        $allExist = true;

        foreach ($pills as [$kind, $label]) {
            $path = self::path($kind, $label);

            if ($disk->exists($path)) {
                continue;
            }

            if (microtime(true) > $deadline) {
                return false;
            }

            $renderedPath = null;

            try {
                $renderedPath = $this->renderer->render('PrLinePill', ['theme' => 'light', 'kind' => $kind, 'label' => $label]);
                $disk->put($path, (string) file_get_contents($renderedPath));
            } catch (\Throwable $exception) {
                Log::warning('Review pill render failed', ['kind' => $kind, 'label' => $label, 'error' => $exception->getMessage()]);
                $allExist = false;
            } finally {
                if ($renderedPath !== null) {
                    @unlink($renderedPath);
                }
            }
        }

        return $allExist;
    }
}
