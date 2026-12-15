<?php

namespace App\Http\Controllers\Tasks;

use App\Channels\GitHub\AppService;
use App\Enums\TaskMode;
use App\Http\Controllers\Controller;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Serves an image from a review task's PR body. On a private repository a
 * `github.com/user-attachments/assets/{asset}` URL needs a browser session
 * on github.com, so the dashboard links here instead. The task's stored PR
 * body is rendered by GitHub with the app's token, which yields a
 * short-lived signed URL for each upload, and the image is streamed back.
 * Rendering the stored body keeps working after the author edits the PR
 * and replaces its images.
 */
class PullRequestImageController extends Controller
{
    private const CONNECT_TIMEOUT_SECONDS = 2;

    private const APP_TIMEOUT_SECONDS = 3;

    private const WEB_TIMEOUT_SECONDS = 8;

    private const MAX_CACHED_BYTES = 3_000_000;

    private const IMAGE_CACHE_MINUTES = 30;

    public function __invoke(YakTask $task, string $asset, AppService $github, bool $isTimeBounded = false): Response
    {
        $context = json_decode((string) $task->context, true) ?: [];
        $body = (string) ($context['body'] ?? '');
        abort_if($task->mode !== TaskMode::Review || ! str_contains($body, $asset), 404);

        $repoFullName = Repository::where('slug', $task->repo)->value('github_full_name');
        abort_if($repoFullName === null, 404);

        // The signed URLs expire after about five minutes, so the rendered
        // body is reused only briefly by the other images on the same page.
        try {
            return $this->streamImage($task, $asset, $body, $repoFullName, $github, $isTimeBounded);
        } catch (ConnectionException $exception) {
            // The app's web view cannot wait on GitHub; the web page keeps its own behavior.
            throw_unless($isTimeBounded, $exception);

            abort(503, 'GitHub did not answer in time.');
        }
    }

    private function streamImage(YakTask $task, string $asset, string $body, string $repoFullName, AppService $github, bool $isTimeBounded): Response
    {
        $imageKey = "pr-image:{$task->id}:" . sha1($asset);
        $cachedImage = Cache::get($imageKey);

        if (is_array($cachedImage) && isset($cachedImage['base64Body'], $cachedImage['contentType'])) {
            return $this->imageResponse((string) base64_decode($cachedImage['base64Body'], true), $cachedImage['contentType']);
        }

        $cacheKey = "pr-body-html:{$task->id}";
        $bodyHtml = Cache::get($cacheKey);

        if (! is_string($bodyHtml)) {
            $bodyHtml = (string) $github->renderMarkdown(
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
        // They are base64-encoded because the database cache store keeps values in a text column that rejects raw binary.
        if (strlen($image->body()) <= self::MAX_CACHED_BYTES) {
            Cache::put($imageKey, ['base64Body' => base64_encode($image->body()), 'contentType' => $contentType], now()->addMinutes(self::IMAGE_CACHE_MINUTES));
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
