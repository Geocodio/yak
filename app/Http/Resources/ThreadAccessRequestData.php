<?php

namespace App\Http\Resources;

use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\User;
use App\Services\Threads\ThreadAccessRequests;
use App\Services\Threads\ThreadSecretFiles;

/**
 * The open access requests on a private thread, for its owner. Mirrored by
 * `ThreadAccessRequests` in resources/js/types/thread-share.ts.
 */
class ThreadAccessRequestData
{
    /**
     * Null when the viewer has nothing to decide. The secret file names come with the requests, because saying yes
     * lets the person read what those files held.
     *
     * @return array{requests: list<array{id: int, person: array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}|null}>, secretFiles: list<string>}|null
     */
    public static function openFor(Thread $thread, ?User $viewer): ?array
    {
        $requests = $viewer === null ? collect() : app(ThreadAccessRequests::class)->openFor($viewer, $thread);

        if ($requests->isEmpty()) {
            return null;
        }

        $person = PersonRefData::resolver($thread);

        return [
            'requests' => array_values($requests->map(fn (ThreadAccessRequest $request): array => ['id' => $request->id, 'person' => $person($request->user)])->all()),
            'secretFiles' => app(ThreadSecretFiles::class)->for($thread->rootThread())['files'],
        ];
    }
}
