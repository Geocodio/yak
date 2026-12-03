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
        return in_array($kind, self::KINDS, true) && preg_match('/\\AL[0-9]{1,6}\\z/', $label) === 1;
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
     * Draws every missing pill and stores it only when the render is a
     * complete PNG. Never throws. The 60 second limit is checked between
     * renders only, because a render cannot be interrupted, so the call can
     * overrun it by one render. The result comes from what exists on the
     * disk afterwards.
     *
     * @param  array<mixed>  $pills  a list of [kind, label] pairs; anything else makes it return false
     */
    public function ensure(array $pills): bool
    {
        try {
            foreach ($pills as $pill) {
                if (! is_array($pill) || ! array_is_list($pill) || count($pill) !== 2
                    || ! is_string($pill[0]) || ! is_string($pill[1]) || ! self::isValid($pill[0], $pill[1])) {
                    return false;
                }
            }

            $disk = Storage::disk('artifacts');
            $deadline = now()->getTimestamp() + self::TIME_LIMIT_SECONDS;

            foreach ($pills as [$kind, $label]) {
                $path = self::path($kind, $label);

                if (self::isStored($kind, $label)) {
                    continue;
                }

                if (now()->getTimestamp() > $deadline) {
                    break;
                }

                $renderedPath = null;
                $temporaryPath = 'review-pills/.tmp-' . bin2hex(random_bytes(6)) . '.png';

                try {
                    $renderedPath = $this->renderer->render('PrLinePill', ['theme' => 'light', 'kind' => $kind, 'label' => $label]);
                    $bytes = @file_get_contents($renderedPath);

                    if (! is_string($bytes) || ! self::isPng($bytes)) {
                        throw new \RuntimeException('the render is not a PNG');
                    }

                    if (! $disk->put($temporaryPath, $bytes) || ! $disk->move($temporaryPath, $path)) {
                        throw new \RuntimeException('the pill could not be written');
                    }
                } catch (\Throwable $exception) {
                    Log::warning('Review pill render failed', ['kind' => $kind, 'label' => $label, 'error' => $exception->getMessage()]);
                    $disk->delete($temporaryPath);
                } finally {
                    if ($renderedPath !== null) {
                        @unlink($renderedPath);
                    }
                }
            }

            foreach ($pills as [$kind, $label]) {
                if (! self::isStored($kind, $label)) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable $exception) {
            Log::warning('Review pills could not be ensured', ['error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * True when the pill is stored and starts with the PNG signature. A
     * broken file counts as missing.
     */
    public static function isStored(string $kind, string $label): bool
    {
        $disk = Storage::disk('artifacts');
        $path = self::path($kind, $label);

        if (! $disk->exists($path)) {
            return false;
        }

        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            return false;
        }

        $head = (string) fread($stream, 8);
        fclose($stream);

        return self::isPng($head);
    }

    public static function isPng(string $bytes): bool
    {
        return str_starts_with($bytes, "\x89PNG\r\n\x1a\n");
    }
}
