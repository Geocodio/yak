<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ThreadActionRefused;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * How the project pages answer an action: back to the page, with a sentence and, where one press can take the change
 * back, an Undo. A refusal is a sentence too. {@see ThreadActionRefused} becomes one in bootstrap/app.php.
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
