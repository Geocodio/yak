<?php

namespace App\Http\Controllers\Automations;

use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\Thread;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationAttention;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * shortcut: no digest sends these links any more, delete it with its route once the last ones sent, good for a week, have expired.
 *
 * Opens a signed link of the digest. The signature middleware refuses a tampered or expired link and the auth
 * middleware sends a visitor who is not logged in to login first, so a chat unfurl or a mail scanner that fetches the
 * link never gets this far. Only a logged-in person who may open the target counts as having looked at the automation.
 */
class AutomationDigestLinkController extends Controller
{
    public function __invoke(Request $request, AutomationAccess $access, ThreadAccess $threads, AutomationAttention $attention): RedirectResponse
    {
        $person = $request->user();
        $automation = $request->query('automation') === null ? null : Automation::query()->findOrFail((int) $request->query('automation'));
        $thread = $request->query('thread') === null ? null : Thread::query()->where('public_id', (string) $request->query('thread'))->firstOrFail();

        abort_unless($person !== null && ($automation === null || $access->mayReadDetails($automation, $person)) && ($thread === null || $threads->canSee($person, $thread)), 403);

        if ($automation !== null) {
            $attention->attended($automation);
        }

        return redirect()->to($thread !== null ? route('threads.show', $thread) : ($automation !== null ? route('automations.show', $automation) : route('automations.index')));
    }
}
