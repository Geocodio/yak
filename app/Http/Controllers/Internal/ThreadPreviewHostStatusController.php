<?php

namespace App\Http\Controllers\Internal;

use App\Enums\DeploymentStatus;
use App\Services\PreviewAccess;
use App\Services\Threads\Preview\ThreadPreviewHosts;
use App\Services\Threads\Preview\ThreadPreviewStatus;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The waking page polls this through Caddy; it never wakes anything. */
class ThreadPreviewHostStatusController
{
    public function __invoke(Request $request, ThreadPreviewHosts $hosts, PreviewAccess $previewAccess, ThreadPreviewStatus $status): Response
    {
        $hostname = strtolower((string) ($request->header('X-Forwarded-Host') ?? $request->getHost()));
        $cookie = $request->cookie(PreviewAccess::COOKIE_NAME);
        $thread = $hosts->threadForHost($hostname);

        $copy = $thread === null ? $hosts->reviewCopyForHost($hostname) : null;

        if (($thread === null && $copy === null) || ! is_string($cookie) || ! $previewAccess->verifyCookie($hostname, $cookie)) {
            return response()->view('threads.preview.not_found', [], 404);
        }

        if ($thread === null) {
            return response()->json(['state' => match ($copy->status) {
                DeploymentStatus::Running => 'ready',
                DeploymentStatus::Failed => 'failing',
                default => 'waking_sandbox',
            }, 'steps' => []]);
        }

        return response()->json($status->for($thread));
    }
}
