<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Registers `/test/app-notes/{page}` for browser tests: the app fixture with the notes script tag the way the preview
 * proxy writes it (`app`), the same page without the tag (`strict`, an app that allows scripts only by nonce), or with
 * the tag added after `?late=<seconds>`. `?parent=<origin>` sets `data-yak-parent`; it defaults to the origin the
 * request came to.
 */
function registerAppNotesFixtureRoutes(): void
{
    Route::get('/test/app-notes/{page}', function (Request $request, string $page) {
        $parent = (string) $request->query('parent', $request->getSchemeAndHttpHost());
        $tag = '<script src="/yak-notes.js" nonce="yaknotes" data-yak-parent="' . e($parent) . '" defer></script>';
        $late = (float) $request->query('late', 0);

        $notesScript = match (true) {
            $page === 'strict' && $late > 0 => '<script>setTimeout(function () { var tag = document.createElement("script"); tag.src = "/yak-notes.js"; tag.setAttribute("data-yak-parent", ' . json_encode($parent) . '); document.head.appendChild(tag); }, ' . (int) ($late * 1000) . ');</script>',
            $page === 'strict' => '',
            default => $tag,
        };

        return response(str_replace('__NOTES_SCRIPT__', $notesScript, (string) file_get_contents(base_path('tests/Fixtures/app-notes/app.html'))))
            ->header('Content-Type', 'text/html; charset=utf-8');
    });
}
