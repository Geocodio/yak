<?php

namespace App\Services\Repositories;

use App\Channels\GitHub\AppService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Serves an image from the text of a pull request. On a private repository a
 * `github.com/user-attachments/assets/{asset}` URL needs a browser session
 * on github.com, so the dashboard links to Yak instead. The text is rendered
 * by GitHub with the app's token, which yields a short-lived signed URL for
 * each upload, and the image is streamed back.
 */
final class PullRequestImages
{
    private const CONNECT_TIMEOUT_SECONDS = 2;

    private const APP_TIMEOUT_SECONDS = 3;

    private const WEB_TIMEOUT_SECONDS = 8;

    private const MAX_CACHED_BYTES = 3_000_000;

    private const IMAGE_CACHE_MINUTES = 30;

    public function __construct(private readonly AppService $github) {}

    /**
     * @param  string  $cacheName  what the text belongs to, such as the id of a task
     *
     * @throws ConnectionException
     */
    public function stream(string $cacheName, string $asset, string $body, string $repoFullName, bool $isTimeBounded): Response
    {
        $imageKey = "pr-image:{$cacheName}:" . sha1($asset);
        $cachedImage = Cache::get($imageKey);

        if (is_array($cachedImage) && isset($cachedImage['base64'])) {
            return $this->imageResponse((string) base64_decode($cachedImage['base64']), $cachedImage['contentType']);
        }

        $cacheKey = "pr-body-html:{$cacheName}";
        // The signed URLs expire after about five minutes, so the rendered
        // body is reused only briefly by the other images on the same page.
        $bodyHtml = Cache::get($cacheKey);

        if (! is_string($bodyHtml)) {
            $bodyHtml = (string) $this->github->renderMarkdown(
                (int) config('yak.channels.github.installation_id'),
                $repoFullName,
                $body,
                $isTimeBounded,
            );

            // A failed render is empty; caching it would 404 every image of the task for minutes.
            if ($bodyHtml !== '') {
                Cache::put($cacheKey, $bodyHtml, now()->addMinutes(3));
            }
        }

        $pattern = '#src="(https://private-user-images\.githubusercontent\.com/[^"]*' . preg_quote($asset, '#') . '[^"]*)"#';
        abort_unless(preg_match($pattern, $bodyHtml, $match) === 1, 404);

        $image = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout($isTimeBounded ? self::APP_TIMEOUT_SECONDS : self::WEB_TIMEOUT_SECONDS)
            ->get(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5));
        $contentType = (string) $image->header('Content-Type');
        abort_unless($image->successful() && Str::startsWith($contentType, ['image/', 'video/']), 404);

        // The signed URL expires, so the bytes are kept for the other requests of the same page and the next visits.
        // They are kept as base64: the database cache store's text column refuses raw image bytes.
        if (strlen($image->body()) <= self::MAX_CACHED_BYTES) {
            Cache::put($imageKey, ['base64' => base64_encode($image->body()), 'contentType' => $contentType], now()->addMinutes(self::IMAGE_CACHE_MINUTES));
        }

        return $this->imageResponse($image->body(), $contentType);
    }

    private function imageResponse(string $body, string $contentType): Response
    {
        return response($body, 200, [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
