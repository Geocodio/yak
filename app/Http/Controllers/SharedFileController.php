<?php

namespace App\Http\Controllers;

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\YakTask;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Services\SharedFiles\MarkdownDocument;
use App\Support\ServedFile;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One shared file by its unguessable id. People who can read the thread may always open it; when the file is shared
 * with the team any signed-in user may. Everyone else gets a 404, which ThreadUnavailablePage turns into a page that
 * offers to ask the thread's owner for access. Nothing here names the thread, so a teammate without thread access sees
 * the file alone.
 */
class SharedFileController extends Controller
{
    /**
     * Ends every CSS animation at once, on its last frame, so a page that fades in is not left blank. A row of small
     * pictures that kept moving would take the browser's whole main thread. At the end of the page, where a browser still reads it.
     */
    private const string STILL = '<style>*,*::before,*::after{animation-duration:1ms!important;animation-delay:0s!important;animation-iteration-count:1!important;transition:none!important}</style>';

    public function show(Request $request, string $publicId): Response|BinaryFileResponse
    {
        $file = $this->openable($request, $publicId);

        return match ($file->sharedKind()) {
            'report' => response()->view('shared-files.viewer', [
                'file' => $file,
                'rawUrl' => route('shared-files.raw', ['publicId' => $file->public_id]),
                'downloadUrl' => route('shared-files.raw', ['publicId' => $file->public_id, 'download' => 1]),
            ]),
            default => $this->deliver($file, inline: ServedFile::isInlineSafe((string) $file->filename)),
        };
    }

    /**
     * The file's bytes, for the viewer's frame and for downloads. An HTML report is served in a sandbox so a
     * report's scripts run in an opaque origin (`allow-scripts` without `allow-same-origin`), so they
     * cannot read Yak's cookies or storage or call Yak as the person, whether framed or opened directly. Sharing
     * with the team shares the file as it is now: a version other than the current one is served only to people
     * who can read the thread, and everyone else gets the missing-file 404. With `still` nothing in a report moves, for
     * its small picture.
     */
    public function raw(Request $request, string $publicId): Response|BinaryFileResponse|StreamedResponse
    {
        $file = $this->openable($request, $publicId);

        if ($request->boolean('download')) {
            return $this->deliver($file, inline: false);
        }

        $inline = ServedFile::isInlineSafe((string) $file->filename);
        $file->load('versions');
        $version = $this->requestedVersion($request, $file);
        $keptPath = $file->hasKeptVersion($version) && Storage::disk('artifacts')->exists($file->versionPath($version))
            ? $file->versionPath($version)
            : null;

        abort_if($keptPath === null && $version !== $file->currentVersion(), 404);
        abort_if($version !== $file->currentVersion() && ! $this->canReadThread($request, $file), 404);

        $path = $keptPath ?? (string) $file->disk_path;

        if (MarkdownDocument::isMarkdown((string) $file->filename)) {
            return $this->markdown($request, $file, $path);
        }

        if ($file->sharedKind() === 'report' && $request->boolean('still')) {
            return ServedFile::streamed((string) Storage::disk('artifacts')->get($path) . self::STILL, $file->filename, $inline);
        }

        if (! ($file->sharedKind() === 'report' && $request->boolean('notes'))) {
            return ServedFile::response(Storage::disk('artifacts')->path($path), $file->filename, $inline);
        }

        return ServedFile::streamed($this->withNotesScript((string) Storage::disk('artifacts')->get($path)), $file->filename, $inline);
    }

    /**
     * A Markdown file as Yak shows it: rendered into a page with element ids, the notes script when asked, and the
     * same sandbox an HTML report gets. With `source` it is the Markdown itself as text, sent from disk. A file over
     * the formatting cap is never read into memory: it gets a short page that points to its source.
     */
    private function markdown(Request $request, Artifact $file, string $path): BinaryFileResponse|StreamedResponse
    {
        $disk = Storage::disk('artifacts');

        if ($request->boolean('source')) {
            return ServedFile::response($disk->path($path), (string) $file->filename, true, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $html = $disk->size($path) > MarkdownDocument::MAX_FORMATTED_BYTES
            ? MarkdownDocument::tooLarge((string) $file->filename)
            : MarkdownDocument::render((string) $disk->get($path), (string) $file->filename);

        return ServedFile::streamed($request->boolean('notes') ? $this->withNotesScript($html) : $html, (string) $file->filename, true, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => 'sandbox allow-scripts',
        ]);
    }

    /**
     * Mermaid's browser build, which shared Markdown files load to draw their diagrams. It is a public library, so it
     * is served without a session.
     */
    public function mermaid(): BinaryFileResponse
    {
        return response()->file(base_path('node_modules/mermaid/dist/mermaid.min.js'), [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    /**
     * The version the request asks for: the current one without `version`, else the number, which must be a plain positive integer.
     */
    private function requestedVersion(Request $request, Artifact $file): int
    {
        $asked = $request->query('version');

        if ($asked === null) {
            return $file->currentVersion();
        }

        abort_unless(is_string($asked) && ctype_digit($asked) && (int) $asked >= 1, 404);

        return (int) $asked;
    }

    /**
     * Puts the notes script first in `<head>` so its capture listeners run before the file's own. Without a head it
     * goes after `<html>`, else after the byte order mark and the doctype, else at the very start. Tags inside
     * comments do not count, and only the first 64 KiB are searched.
     */
    private function withNotesScript(string $html): string
    {
        $script = '<script>' . (string) file_get_contents(public_path('yak-notes.js')) . '</script>';
        $bom = str_starts_with($html, "\xEF\xBB\xBF") ? 3 : 0;
        $head = substr($html, 0, 65536);

        foreach (['head', 'html'] as $tag) {
            if (preg_match_all('/<!--.*?-->|<' . $tag . '(?:\s[^>]*)?>/is', $head, $matches, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }

            foreach ($matches[0] as [$text, $offset]) {
                if (! str_starts_with($text, '<!--')) {
                    $end = $offset + strlen($text);

                    return substr($html, 0, $end) . $script . substr($html, $end);
                }
            }
        }

        $at = $bom;

        if (preg_match('/\G\s*(?:<!--.*?-->\s*)*<!doctype[^>]*>/is', $head, $doctype, 0, $bom) === 1) {
            $at = $bom + strlen($doctype[0]);
        }

        return substr($html, 0, $at) . $script . substr($html, $at);
    }

    private function openable(Request $request, string $publicId): Artifact
    {
        $file = Artifact::query()->shared()->where('public_id', $publicId)->first();

        abort_if($file === null, 404);
        abort_unless(($file->shared_with_team && $this->mayOpenThroughTeamLink($request, $file)) || $this->canReadThread($request, $file), 404);
        abort_unless(Storage::disk('artifacts')->exists((string) $file->disk_path), 404);

        return $file;
    }

    private function threadOf(Artifact $file): ?Thread
    {
        $task = YakTask::query()->withoutGlobalScopes()->find($file->yak_task_id);

        return $task?->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);
    }

    /** The whole team is everyone who can open the repository that the file is about. */
    private function mayOpenThroughTeamLink(Request $request, Artifact $file): bool
    {
        $thread = $this->threadOf($file);
        $user = $request->user() ?? abort(401);
        $people = app(RepositoryPeople::class);

        if ($thread === null) {
            return $people->canSeeSlug($user, (string) YakTask::query()->withoutGlobalScopes()->whereKey($file->yak_task_id)->value('repo'));
        }

        return $people->canSeeThread($user, $thread) && app(ConnectionSensitivity::class)->mayOpenFilesOf($thread, $user);
    }

    private function canReadThread(Request $request, Artifact $file): bool
    {
        $thread = $this->threadOf($file);

        return $thread !== null && Gate::forUser($request->user())->allows('view', $thread);
    }

    private function deliver(Artifact $file, bool $inline): BinaryFileResponse
    {
        return ServedFile::response(Storage::disk('artifacts')->path((string) $file->disk_path), $file->filename, $inline);
    }
}
