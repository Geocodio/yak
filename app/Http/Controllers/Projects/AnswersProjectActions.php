<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ThreadActionRefused;
use App\Models\User;
use App\Services\Projects\LinearProjects;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * How the project pages answer an action: back to the page, with a sentence and, where one press can take the change
 * back, an Undo. A refusal is a sentence too. {@see ThreadActionRefused} becomes one in bootstrap/app.php.
 *
 * @phpstan-import-type JoinedThreads from LinearProjects
 */
trait AnswersProjectActions
{
    protected function person(Request $request): User
    {
        return $request->user() ?? abort(401);
    }

    protected function done(string $message, ?string $undoUrl = null): RedirectResponse
    {
        $response = back()->with('success', $message);

        return $undoUrl === null ? $response : $response->with('flashUndo', $undoUrl);
    }

    /**
     * Which threads came along when a project got its Linear project. The person must read that the whole team sees a
     * thread of theirs that was private.
     *
     * @param  JoinedThreads  $joined
     */
    protected function joinedSentence(array $joined, string $which = 'open'): string
    {
        return "{$joined['joined']} {$which} " . Str::plural('thread', $joined['joined']) . ' joined.' . match ($joined['opened']) {
            0 => '',
            1 => ' One of yours was private. Everyone on the team sees it now.',
            default => " {$joined['opened']} of yours were private. Everyone on the team sees them now.",
        };
    }

    /**
     * @param  Closure(): RedirectResponse  $action
     */
    protected function allowed(Closure $action): RedirectResponse
    {
        try {
            return $action();
        } catch (AuthorizationException $exception) {
            return back()->with('error', $exception->getMessage());
        }
    }
}
