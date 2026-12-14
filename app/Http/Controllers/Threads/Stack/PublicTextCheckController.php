<?php

namespace App\Http\Controllers\Threads\Stack;

use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\Stack\SendPublicTextRequest;
use App\Models\PublicTextCheck;
use App\Models\Thread;
use App\Models\User;
use App\Services\Stacks\PublicTextChecks;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A person sends the text for a public sub-thread, or leaves it out. Needs the right to drive the main thread; no
 * agent tool reaches these actions.
 */
class PublicTextCheckController extends Controller
{
    public function send(SendPublicTextRequest $request, Thread $thread, PublicTextCheck $check, PublicTextChecks $checks): RedirectResponse
    {
        $text = (string) $request->validated('text');
        $revision = (int) $request->validated('revision');

        return $this->run($request, $thread, $check, fn (User $person) => $checks->send($check, $text, $person, $revision));
    }

    public function leaveOut(Request $request, Thread $thread, PublicTextCheck $check, PublicTextChecks $checks): RedirectResponse
    {
        Gate::authorize('drive', $thread);

        return $this->run($request, $thread, $check, fn (User $person) => $checks->leaveOut($check, $person));
    }

    /**
     * @param  Closure(User): void  $action
     */
    private function run(Request $request, Thread $thread, PublicTextCheck $check, Closure $action): RedirectResponse
    {
        abort_unless($check->root_thread_id === $thread->id, 404);

        $person = $request->user();
        abort_unless($person instanceof User, 403);

        try {
            $action($person);
        } catch (ThreadActionRefused $refusal) {
            return back()->withErrors(['stack' => $refusal->getMessage()]);
        }

        return back();
    }
}
