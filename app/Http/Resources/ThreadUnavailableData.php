<?php

namespace App\Http\Resources;

use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadAccessRequests;
use Illuminate\Support\Str;

/**
 * The page a signed-in person gets for a link that does not open: to a thread, to
 * a file in one, or to any other page. A private thread says that it exists and who owns it, and nothing else: no
 * title, repository or content. Mirrored by `ThreadUnavailableData` in
 * resources/js/types/thread-share.ts.
 */
class ThreadUnavailableData
{
    /**
     * @param  'thread'|'file'|'page'  $subject  what the link leads to
     * @return array{subject: 'thread'|'file'|'page', state: 'private'|'missing', threadId: ?string, owner: ?array{name: string, firstName: string}, request: 'none'|'pending'|'declined'}
     */
    public static function for(User $viewer, ?Thread $thread, string $subject = 'thread'): array
    {
        if ($thread === null) {
            return ['subject' => $subject, 'state' => 'missing', 'threadId' => null, 'owner' => null, 'request' => 'none'];
        }

        $owner = User::query()->find($thread->effectiveOwnerUserId());

        return [
            'subject' => $subject,
            'state' => 'private',
            'threadId' => $thread->public_id,
            'owner' => $owner === null ? null : ['name' => $owner->name, 'firstName' => Str::before(trim($owner->name), ' ')],
            'request' => app(ThreadAccessRequests::class)->stateFor($viewer, $thread),
        ];
    }
}
