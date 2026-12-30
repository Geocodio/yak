<?php

namespace App\Http\Controllers\Reviews;

use App\Http\Controllers\Controller;
use App\Services\Reviews\ReviewReads;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The code of a pull request at the commit the page has on screen: the diffs, the list of all files, and one whole file.
 * Every answer comes at once and says whether GitHub has answered yet.
 */
class ReviewCodeController extends Controller
{
    private const SHA = ['required', 'string', 'regex:/^[0-9a-f]{40,64}$/i'];

    /** The files of the whole pull request, or with `from` only what changed since that commit. */
    public function files(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        /** @var array{head: string, base: string, from?: string|null} $input */
        $input = $request->validate(['head' => self::SHA, 'base' => ['required', 'string', 'max:255'], 'from' => ['nullable', ...array_slice(self::SHA, 1)]]);

        return response()->json(isset($input['from'])
            ? ReviewReads::range($user, $repository, $input['from'], $input['head'], $request->boolean('retry'))
            : ReviewReads::files($user, $repository, $number, $input['head'], $input['base'], $request->boolean('retry')));
    }

    public function tree(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);

        return response()->json(ReviewReads::tree($user, $repository, (string) $request->validate(['head' => self::SHA])['head'], $request->boolean('retry')));
    }

    public function content(Request $request, string $repoSlug, int $number): JsonResponse
    {
        [$user, $repository] = ReviewController::resolve($request, $repoSlug);
        /** @var array{head: string, path: string} $input */
        $input = $request->validate(['head' => self::SHA, 'path' => ['required', 'string', 'max:4096', 'not_regex:#(^|/)\.{0,2}(/|$)#']]);

        return response()->json(ReviewReads::content($user, $repository, $input['head'], $input['path'], $request->boolean('retry')));
    }
}
