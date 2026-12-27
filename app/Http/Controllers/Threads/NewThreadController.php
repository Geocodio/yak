<?php

namespace App\Http\Controllers\Threads;

use App\Channels\ChannelRegistry;
use App\Enums\ThreadStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\NewThreadData;
use App\Http\Resources\PullRequestThreadHoldData;
use App\Models\Thread;
use App\Services\Linear\LinearTickets;
use App\Services\Threads\ExistingWork\OpenWorkList;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NewThreadController extends Controller
{
    public function __invoke(Request $request, OpenWorkList $work, LinearTickets $tickets): Response
    {
        return Inertia::render('Threads/New', [
            ...NewThreadData::for($request->user()),
            'myPullRequests' => fn (): array => $work->readMine($request->user() ?? abort(403)),
            'linearTickets' => fn (): ?array => $tickets->read($request->user() ?? abort(403)),
            'follows' => $this->follows($request),
            ...(($addressStart = PullRequestThreadHoldData::start(is_string($request->query('address')) ? $request->query('address') : null)) === null ? [] : ['addressStart' => $addressStart]),
            'emailToYakAddress' => app(ChannelRegistry::class)->for('email')?->enabled() === true
                ? (string) config('yak.channels.email.inbound_address')
                : null,
        ]);
    }

    /**
     * The closed thread a follow-up continues, as `{id, title}`, when the person can see it.
     *
     * @return array{id: string, title: string, isPrivate: bool}|null
     */
    private function follows(Request $request): ?array
    {
        $publicId = $request->query('follows');
        $thread = is_string($publicId) ? Thread::query()->visibleTo($request->user())->where('public_id', $publicId)->where('status', ThreadStatus::Closed)->first() : null;

        return $thread === null ? null : ['id' => $thread->public_id, 'title' => $thread->title, 'isPrivate' => $thread->isPrivate()];
    }
}
