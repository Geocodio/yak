<?php

namespace App\Http\Controllers;

use App\Models\Artifact;
use App\Models\YakTask;
use App\Support\ServedFile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ArtifactController extends Controller
{
    public function show(Request $request, YakTask $task, string $filename): BinaryFileResponse|StreamedResponse
    {
        $artifact = $task->artifacts()
            ->where('filename', $filename)
            ->firstOrFail();

        if (! $request->hasValidSignature() && ! $request->user()) {
            abort(403, 'Invalid or expired signed URL.');
        }

        abort_unless(Storage::disk('artifacts')->exists($artifact->disk_path), 404, 'Artifact file not found.');

        $this->abortWhenRangeStartsPastEnd($request, $artifact->disk_path);

        return ServedFile::response(
            Storage::disk('artifacts')->path($artifact->disk_path),
            $filename,
            inline: ServedFile::isInlineSafe($filename),
        );
    }

    /**
     * Symfony ignores a Range whose start lies past the end and answers 200
     * with the whole file. For a plain GET, answer 416 instead. A Range that
     * Symfony ignores anyway (If-Range present, HEAD, reversed range-spec)
     * is left to it.
     */
    private function abortWhenRangeStartsPastEnd(Request $request, string $diskPath): void
    {
        if (! $request->isMethod('GET') || $request->headers->has('If-Range')) {
            return;
        }

        if (! preg_match('/^bytes=(\d+)-(\d*)$/i', (string) $request->header('Range'), $matches)) {
            return;
        }

        $start = (int) $matches[1];

        if ($matches[2] !== '' && (int) $matches[2] < $start) {
            return;
        }

        $size = Storage::disk('artifacts')->size($diskPath);

        if ($start >= $size) {
            abort(416, 'Range not satisfiable.', ['Content-Range' => "bytes */{$size}"]);
        }
    }

    public function viewer(Request $request, YakTask $task, string $filename): Response
    {
        $artifact = $task->artifacts()
            ->where('filename', $filename)
            ->firstOrFail();

        abort_unless((bool) $request->user(), 403);

        return response()->view('artifacts.viewer', [
            'task' => $task,
            'artifact' => $artifact,
        ]);
    }

    /**
     * Permanent, unsigned delivery for the two image roles a PR body
     * embeds. GitHub's camo proxy re-fetches these long after a signed
     * URL would have expired, so the token is the only credential and
     * the route refuses every other role. Nothing here lists artifacts.
     */
    public function publicImage(string $token): BinaryFileResponse
    {
        $artifact = Artifact::query()
            ->where('public_token', $token)
            ->whereIn('role', Artifact::SERVED_ROLES)
            ->first();

        abort_if($artifact === null, 404);
        $isScreenshot = $artifact->role === 'screenshot';
        abort_if($isScreenshot && ! $artifact->conversationHasOpenPullRequest(), 404);
        abort_unless(Storage::disk('artifacts')->exists($artifact->disk_path), 404);

        $response = ServedFile::response(
            Storage::disk('artifacts')->path($artifact->disk_path),
            $artifact->filename,
            inline: ServedFile::isInlineSafe($artifact->filename),
            headers: $isScreenshot ? [] : ['Cache-Control' => 'public, max-age=31536000'],
        );

        if ($isScreenshot) {
            $response->setPrivate();
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
