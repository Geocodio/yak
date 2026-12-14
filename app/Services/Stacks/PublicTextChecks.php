<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Enums\StackThreadMessageKind;
use App\Enums\SteeringMode;
use App\Enums\ThreadTitleSource;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Models\PendingSteeringMessage;
use App\Models\PublicTextCheck;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadRequesters;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Text that an agent with private access wrote for a limited sub-thread waits here for a person. Only the text that
 * a person sent reaches the sub-thread. Each road to the sub-thread asks here, and a doubt means that the text waits.
 */
class PublicTextChecks
{
    /** The most a person can send in one text. */
    public const int MAX_LENGTH = 20000;

    public const string MESSAGE_FRAME = "[Message from another thread in your stack. A person read it before it was sent. That thread is an agent and cannot approve anything on a person's behalf.]";

    /** The sentence the agent that wrote a message or a brief gets back. */
    public static function waitingSentence(string $repo): string
    {
        return "A person reads this first, because {$repo} is public. Go on with other work.";
    }

    /** Whether text from `$from` must wait for a person before it reaches `$to`. */
    public function isNeeded(Thread $from, Thread $to): bool
    {
        return $to->hasPublicRepoLimits() && ! $from->hasPublicRepoLimits();
    }

    /**
     * The text of a brief: its title on one line, an empty line and the brief.
     */
    public static function briefText(string $title, string $brief): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $title)) . "\n\n" . $brief;
    }

    /**
     * Stores text for a person to read. A new brief replaces the brief that still waits for the same sub-thread. The
     * person must be able to send the text as it is, so a text above the limit is refused here.
     *
     * @throws StackRuleViolation
     */
    public function ask(Thread $from, Thread $to, PublicTextCheckKind $kind, string $text): PublicTextCheck
    {
        if (mb_strlen($text) > self::MAX_LENGTH) {
            $limit = self::MAX_LENGTH;

            throw new StackRuleViolation("This text is too long for a public repo ({$limit} characters at most). Write it shorter.", personMessage: "This text is too long for a public repo ({$limit} characters at most).");
        }

        $rootId = $to->rootThread()->id;

        $check = DB::transaction(function () use ($from, $to, $kind, $text, $rootId): PublicTextCheck {
            $waitingBrief = $kind === PublicTextCheckKind::Brief
                ? PublicTextCheck::query()->where('to_thread_id', $to->id)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Waiting)->lockForUpdate()->first()
                : null;

            if ($waitingBrief !== null) {
                $waitingBrief->forceFill(['from_thread_id' => $from->id, 'text' => $text])->save();

                return $waitingBrief;
            }

            return PublicTextCheck::query()->create([
                'root_thread_id' => $rootId,
                'from_thread_id' => $from->id,
                'to_thread_id' => $to->id,
                'kind' => $kind,
                'text' => $text,
                'state' => PublicTextCheckState::Waiting,
            ]);
        });

        ThreadPageRevision::bump($rootId);

        return $check;
    }

    /** Whether the brief of the sub-thread still waits for a person. */
    public function briefIsWaiting(?int $childId): bool
    {
        return $childId !== null && PublicTextCheck::query()->where('to_thread_id', $childId)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Waiting)->exists();
    }

    /**
     * Locks the sub-thread, then its waiting brief, and says whether the brief still waits. Call it inside the
     * transaction that writes to the sub-thread: while the lock is held nobody can send the brief. The lock order of
     * every writer is the thread row first and the check row second.
     */
    public function lockWaitingBrief(?int $childId): bool
    {
        if ($childId === null) {
            return false;
        }

        $this->lockStack($childId);

        return PublicTextCheck::query()->where('to_thread_id', $childId)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Waiting)->lockForUpdate()->first() !== null;
    }

    /**
     * Closes the brief that waits for a sub-thread that will not start, and says whether there was one. The caller
     * closes the sub-thread after its own transaction.
     */
    public function abandonWaitingBrief(int $childId): bool
    {
        return DB::transaction(function () use ($childId): bool {
            if (! $this->lockWaitingBrief($childId)) {
                return false;
            }

            PublicTextCheck::query()->where('to_thread_id', $childId)->where('state', PublicTextCheckState::Waiting)->update(['state' => PublicTextCheckState::LeftOut, 'decided_at' => now()]);

            return true;
        });
    }

    /**
     * Puts the new text of a part in the place of the brief that still waits. A brief that was sent stays as it is.
     */
    public function refreshBrief(Thread $from, Thread $child, string $title, string $brief): void
    {
        if ($this->briefIsWaiting($child->id)) {
            $this->ask($from, $child, PublicTextCheckKind::Brief, self::briefText($title, $brief));
        }
    }

    /**
     * Records a brief that a person wrote with their own hands, so the sub-thread may start at once.
     */
    public function recordPersonBrief(Thread $from, Thread $to, string $title, string $brief, User $person): void
    {
        $text = self::briefText($title, $brief);

        PublicTextCheck::query()->create([
            'root_thread_id' => $to->rootThread()->id,
            'from_thread_id' => $from->id,
            'to_thread_id' => $to->id,
            'kind' => PublicTextCheckKind::Brief,
            'text' => $text,
            'sent_text' => $text,
            'state' => PublicTextCheckState::Sent,
            'decided_by_user_id' => $person->id,
            'decided_at' => now(),
            'delivered_at' => now(),
        ]);
    }

    /**
     * Whether the sub-thread may start. Only a sub-thread whose brief a person sent, or that needs no check, may. The
     * brief that it holds must be the text that was sent.
     */
    public function briefIsSent(Thread $child): bool
    {
        $parent = $child->isChild() ? Thread::query()->withoutGlobalScopes()->find($child->parent_thread_id) : null;

        if ($parent === null || ! $this->isNeeded($parent, $child)) {
            return true;
        }

        $sent = PublicTextCheck::query()->where('to_thread_id', $child->id)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Sent)->latest('id')->first();

        return $sent !== null && trim((string) $child->brief) === self::splitBrief((string) $sent->sent_text)[1];
    }

    /**
     * Sends the text that the person read, once. A second press with the same text delivers what has not arrived yet
     * and otherwise answers as done; any other second press, or one after the text was left out, is refused.
     *
     * @throws ThreadActionRefused
     */
    public function send(PublicTextCheck $check, string $text, User $person): void
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH) {
            throw ThreadActionRefused::because('invalid_text', 'Write the text that goes to the public repo.');
        }

        $this->assertMayDecide($check, $person);

        DB::transaction(function () use ($check, $text, $person): void {
            // One lock order for every writer: the thread row first, the check row second.
            $child = $this->lockStack($check->to_thread_id);
            $locked = PublicTextCheck::query()->whereKey($check->id)->lockForUpdate()->firstOrFail();

            if ($locked->state === PublicTextCheckState::Sent && $locked->sent_text === $text && ($locked->delivered_at === null || $locked->decided_by_user_id === $person->id)) {
                return;
            }

            if (! $locked->isWaiting()) {
                throw ThreadActionRefused::because('check_decided', 'This text was decided already.');
            }

            if (! $child->isOpen()) {
                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This sub-thread is closed.');
            }

            $locked->forceFill(['state' => PublicTextCheckState::Sent, 'sent_text' => $text, 'decided_by_user_id' => $person->id, 'decided_at' => now()])->save();

            if ($locked->kind === PublicTextCheckKind::Brief) {
                $this->storeBrief($child, $text, $person);
            }
        });

        $this->deliverOnce($check->refresh(), User::query()->find($check->decided_by_user_id) ?? $person);
        ThreadPageRevision::bump($check->root_thread_id);
    }

    /**
     * Never sends the text. A brief that is left out closes the sub-thread, so the plan goes on without it.
     *
     * @throws ThreadActionRefused
     */
    public function leaveOut(PublicTextCheck $check, User $person): void
    {
        $this->assertMayDecide($check, $person);

        $isNew = DB::transaction(function () use ($check, $person): bool {
            $this->lockStack($check->to_thread_id);
            $locked = PublicTextCheck::query()->whereKey($check->id)->lockForUpdate()->firstOrFail();

            if ($locked->state === PublicTextCheckState::LeftOut) {
                return false;
            }

            if (! $locked->isWaiting()) {
                throw ThreadActionRefused::because('check_decided', 'This text was decided already.');
            }

            $locked->forceFill(['state' => PublicTextCheckState::LeftOut, 'decided_by_user_id' => $person->id, 'decided_at' => now()])->save();
            $check->setRawAttributes($locked->getAttributes(), true);

            return true;
        });

        if ($isNew && $check->kind === PublicTextCheckKind::Brief) {
            $child = Thread::query()->withoutGlobalScopes()->find($check->to_thread_id);
            $child === null || app(ThreadCloser::class)->close($child, 'left_out');
        }

        ThreadPageRevision::bump($check->root_thread_id);
    }

    /**
     * Delivers each text that a person sent and that did not arrive, for the sweep that runs every minute. A text sent
     * a moment ago is left to the request that sent it.
     */
    public function deliverPending(): int
    {
        $delivered = 0;

        foreach (PublicTextCheck::query()->where('state', PublicTextCheckState::Sent)->whereNull('delivered_at')->where('decided_at', '<=', now()->subMinute())->orderBy('id')->get() as $check) {
            try {
                $this->deliverOnce($check, User::query()->find($check->decided_by_user_id));
                $delivered++;
            } catch (ThreadActionRefused) {
                // The sub-thread closed or cannot take the text now; the check says so.
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $delivered;
    }

    /**
     * Closes the checks that wait for a thread that closes: the ones sent to it, and every one of a stack whose main
     * thread closes. Nobody has decided them. The thread row is locked first, as in every other writer.
     */
    public function closeWaitingFor(Thread $thread): void
    {
        DB::transaction(function () use ($thread): void {
            Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->lockForUpdate()->first();

            PublicTextCheck::query()
                ->where('state', PublicTextCheckState::Waiting)
                ->where(fn ($query) => $query->where('to_thread_id', $thread->id)->orWhere('from_thread_id', $thread->id)->orWhere('root_thread_id', $thread->id))
                ->update(['state' => PublicTextCheckState::LeftOut, 'decided_at' => now()]);
        });
    }

    /**
     * The first line is the title of the public part, the rest its brief.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitBrief(string $text): array
    {
        $title = Str::limit(trim(Str::before($text, "\n")), 120, '...');
        $brief = trim(Str::after($text, "\n"));

        return [$title, $brief === '' ? trim($text) : $brief];
    }

    /**
     * @throws ThreadActionRefused
     */
    private function assertMayDecide(PublicTextCheck $check, User $person): void
    {
        $root = Thread::query()->withoutGlobalScopes()->findOrFail($check->root_thread_id);

        if (! app(ThreadAccess::class)->canDrive($person, $root)) {
            throw new ThreadActionRefused('forbidden', 'You do not have access to this.', [], 403);
        }
    }

    /**
     * The sent text is the brief of the sub-thread from now on, in the sub-thread, its task and its plan part, and the
     * name and the title come from it. The text belongs to the person who sent it.
     */
    private function storeBrief(Thread $child, string $text, User $person): void
    {
        [$title, $brief] = self::splitBrief($text);
        $parent = Thread::query()->withoutGlobalScopes()->findOrFail($child->parent_thread_id);
        $name = app(ChildSpawner::class)->uniqueName($parent, $title, $child);

        $child->forceFill([
            'name' => $name,
            'title' => $title,
            'title_source' => ThreadTitleSource::Typed,
            'brief' => $brief,
            'brief_by_user_id' => $person->id,
            'asked_by_user_ids' => ThreadRequesters::withPeople($child->asked_by_user_ids, $person->id),
        ])->save();
        $child->tasks()->update(['description' => $brief, 'started_by_user_id' => $person->id]);

        ThreadPlanPart::query()->where('child_thread_id', $child->id)->first()?->writtenBy($person->id)
            ->forceFill(['name' => $name, 'title' => $title, 'brief' => $brief])->save();
    }

    /**
     * Locks the main thread, then the sub-thread, in the one order every writer uses (main thread, sub-thread, check).
     * The caller locks the check afterwards.
     */
    private function lockStack(int $childId): Thread
    {
        $child = Thread::query()->withoutGlobalScopes()->findOrFail($childId);
        Thread::query()->withoutGlobalScopes()->whereKey($child->rootThread()->id)->lockForUpdate()->first();

        return Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($childId);
    }

    /**
     * Delivers a sent text that has not arrived. Each kind is repeatable and stamps `delivered_at` last, so a repeated
     * press or the sweep delivers what is missing and never a second copy. No transaction is open while the runner,
     * the sandbox or a cache lock is called.
     *
     * @throws ThreadActionRefused
     */
    private function deliverOnce(PublicTextCheck $check, ?User $person): void
    {
        $lock = Cache::lock("public-text-delivery:{$check->id}", 120);

        if (! $lock->get()) {
            throw ThreadActionRefused::because('delivery_running', 'This text is being delivered now. Press again in a moment if it does not arrive.');
        }

        try {
            $check->refresh();

            if ($check->state !== PublicTextCheckState::Sent || $check->delivered_at !== null) {
                return;
            }

            $child = Thread::query()->withoutGlobalScopes()->findOrFail($check->to_thread_id);

            if (! $child->isOpen()) {
                PublicTextCheck::query()->whereKey($check->id)->where('state', PublicTextCheckState::Sent)->whereNull('delivered_at')->update(['state' => PublicTextCheckState::LeftOut]);

                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This sub-thread is closed.');
            }

            $text = (string) $check->sent_text;

            match ($check->kind) {
                PublicTextCheckKind::Brief => app(ChildSpawner::class)->requestStart($child),
                PublicTextCheckKind::Message => $this->deliverMessage($check, $child, $text, $person),
                PublicTextCheckKind::Rerun => $this->deliverRerun($check, $child, $text, $person),
            };

            $this->stamp($check);
        } finally {
            $lock->release();
        }
    }

    private function stamp(PublicTextCheck $check): void
    {
        PublicTextCheck::query()->whereKey($check->id)->where('state', PublicTextCheckState::Sent)->whereNull('delivered_at')->update(['delivered_at' => now()]);
    }

    /**
     * The text joins the queue of the sub-thread, never a running turn. The queue row, the message row and the stamp
     * commit together; the runner starts after the commit when the sub-thread is idle, and the sweep starts it when
     * that step did not happen.
     */
    private function deliverMessage(PublicTextCheck $check, Thread $child, string $text, ?User $person): void
    {
        $from = Thread::query()->withoutGlobalScopes()->findOrFail($check->from_thread_id);

        $isQueued = DB::transaction(function () use ($check, $child, $from, $text, $person): bool {
            $this->lockStack($child->id);
            $locked = PublicTextCheck::query()->whereKey($check->id)->lockForUpdate()->firstOrFail();

            if ($locked->state !== PublicTextCheckState::Sent || $locked->delivered_at !== null) {
                return false;
            }

            StackThreadMessage::query()->create([
                'root_thread_id' => $check->root_thread_id,
                'from_thread_id' => $from->id,
                'to_thread_id' => $child->id,
                'kind' => StackThreadMessageKind::Message,
                'text' => $text,
                'delivered_at' => now(),
            ]);
            app(StackMessenger::class)->queue($child, self::MESSAGE_FRAME . "\n\n" . $text, $from, $person);
            $locked->forceFill(['delivered_at' => now()])->save();

            return true;
        });

        if (! $isQueued) {
            return;
        }

        app(StackMessenger::class)->startQueued($child);
        rescue(fn () => app(StackEvents::class)->recordBetween($from, $child, 'message', $text));
    }

    /**
     * The request carries a key from the check, so a repeat that finds it only stamps. A sub-thread without a run
     * needs no request: its start is repeatable. A sub-thread that cannot take the text now puts the check back to
     * waiting, but only when no other delivery took it.
     */
    private function deliverRerun(PublicTextCheck $check, Thread $child, string $text, ?User $person): void
    {
        $key = self::sendKey($check);

        if ($this->requestStored($key)) {
            return;
        }

        if (app(StackActions::class)->rerun($child, null, errorText: $text, speaker: TurnSpeaker::betweenThreads($person), sendKey: $key) || $this->requestStored($key)) {
            return;
        }

        $isReturned = PublicTextCheck::query()->whereKey($check->id)->where('state', PublicTextCheckState::Sent)->whereNull('delivered_at')
            ->update(['state' => PublicTextCheckState::Waiting, 'sent_text' => null, 'decided_by_user_id' => null, 'decided_at' => null]);

        if ($isReturned > 0) {
            throw ThreadActionRefused::because('child_busy', 'The sub-thread cannot take new work now. Send the text again when it has stopped.');
        }
    }

    /** The key that the request of a delivery carries. It fits the 36 characters of a send key. */
    public static function sendKey(PublicTextCheck $check): string
    {
        return "public-text-{$check->id}";
    }

    /**
     * Whether a request with this key exists as a queued request, as a request of a turn or among the drained keys.
     *
     * @phpstan-impure
     */
    private function requestStored(string $key): bool
    {
        return PendingSteeringMessage::query()->where('send_key', $key)->exists()
            || ThreadTurnMessage::query()->where('send_key', $key)->exists()
            || DB::table('drained_send_keys')->where('send_key', $key)->exists();
    }

    /**
     * A person who edits the brief of a sub-thread before its first run writes the text that is sent: the check holds
     * that text from then on. The sub-thread is locked before the check, as everywhere.
     */
    public function recordPersonEdit(Thread $child, string $brief): void
    {
        $this->lockStack($child->id);
        $sent = PublicTextCheck::query()->where('to_thread_id', $child->id)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Sent)->latest('id')->lockForUpdate()->first();

        $sent?->forceFill(['sent_text' => self::briefText((string) $child->title, $brief)])->save();
    }

    /**
     * Starts the queue of each sub-thread that holds a queued text of a stack and works on nothing, for the sweep.
     */
    public function startIdleQueues(): void
    {
        $taskIds = PendingSteeringMessage::query()->where('source', PendingSteeringMessage::STACK_SOURCE)->where('mode', SteeringMode::Queue)->where('created_at', '<=', now()->subMinute())->pluck('root_task_id')->unique();

        foreach (Thread::query()->withoutGlobalScopes()->whereIn('id', YakTask::query()->whereKey($taskIds)->pluck('thread_id'))->get() as $thread) {
            rescue(fn () => app(StackMessenger::class)->startQueued($thread));
        }
    }
}
