<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadTitleSource;
use App\Enums\TurnState;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\DeliverPublicTextsJob;
use App\Models\PendingSteeringMessage;
use App\Models\PublicTextCheck;
use App\Models\StackThreadMessage;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\ClarificationAnswerSubmitter;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Teleport\ThreadOwnership;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\QueuedMessageRunner;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadRequesters;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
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

    private const string SEND_KEY_PREFIX = 'public-text-';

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
     * @param  array{answers: array<string, array{choices: list<string>, other: string|null}>, note: string|null}|null  $answers  the answer to the questions of the sub-thread that an Answer check carries
     *
     * @throws StackRuleViolation
     */
    public function ask(Thread $from, Thread $to, PublicTextCheckKind $kind, string $text, ?array $answers = null): PublicTextCheck
    {
        if (mb_strlen($text) > self::MAX_LENGTH) {
            $limit = self::MAX_LENGTH;

            throw new StackRuleViolation("This text is too long for a public repo ({$limit} characters at most). Write it shorter.", personMessage: "This text is too long for a public repo ({$limit} characters at most).");
        }

        $rootId = $to->rootThread()->id;

        $isNew = false;
        $check = DB::transaction(function () use ($from, $to, $kind, $text, $rootId, $answers, &$isNew): PublicTextCheck {
            $waitingBrief = $kind === PublicTextCheckKind::Brief
                ? PublicTextCheck::query()->where('to_thread_id', $to->id)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Waiting)->lockForUpdate()->first()
                : null;

            if ($waitingBrief !== null) {
                $waitingBrief->forceFill(['from_thread_id' => $from->id, 'text' => $text, 'revision' => $waitingBrief->revision + 1])->save();

                return $waitingBrief;
            }

            $isNew = true;

            return PublicTextCheck::query()->create([
                'root_thread_id' => $rootId,
                'from_thread_id' => $from->id,
                'to_thread_id' => $to->id,
                'kind' => $kind,
                'text' => $text,
                'answers' => $answers,
                'state' => PublicTextCheckState::Waiting,
            ]);
        });

        ThreadPageRevision::bump($rootId);

        // A revised brief is the same wait, so only a new text tells the person.
        if ($isNew) {
            DB::afterCommit(fn () => $this->tellDecider($check, $to));
        }

        return $check;
    }

    /**
     * Tells the person whose request the text belongs to that it waits for them, in the same way a question does: a
     * push to the sub-thread page, unless they have that page open. Without a requester it is the owner of the main
     * thread, the person both pages name.
     */
    private function tellDecider(PublicTextCheck $check, Thread $child): void
    {
        rescue(function () use ($check, $child): void {
            $person = User::query()->find(ActiveRequester::personIdFor($child, $child->tasks()->orderBy('id')->get()) ?? $child->rootThread()->owner_user_id);

            if ($person === null) {
                return;
            }

            $title = match ($check->kind) {
                PublicTextCheckKind::Brief => 'Brief to review',
                PublicTextCheckKind::Rerun => 'New try to review',
                default => 'Message to review',
            };

            app(ThreadPush::class)->send(PushEvent::NeedsYou, $child, [$person], (string) $child->title, "public-text-{$check->id}", null, $title);
        });
    }

    /** Whether the brief of the sub-thread still waits for a person. */
    public function briefIsWaiting(?int $childId): bool
    {
        return $childId !== null && PublicTextCheck::query()->where('to_thread_id', $childId)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Waiting)->exists();
    }

    /**
     * Locks the sub-thread, then its waiting brief, and says whether the brief still waits. Call it inside the
     * transaction that writes to the sub-thread: while the lock is held nobody can send the brief.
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
     * A person who edits the brief of a sub-thread before its first run writes the text that is sent: the check holds
     * that text from then on.
     */
    public function recordPersonEdit(Thread $child, string $brief): void
    {
        $this->lockStack($child->id);
        $sent = PublicTextCheck::query()->where('to_thread_id', $child->id)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Sent)->latest('id')->lockForUpdate()->first();

        $sent?->forceFill(['sent_text' => self::briefText((string) $child->title, $brief)])->save();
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
     * Sends the text that the person read, once. A press that names a revision other than the waiting one is refused. A second press with the same text delivers what has not arrived yet
     * and otherwise answers as done; any other second press, or one after the text was left out, is refused.
     *
     * @throws ThreadActionRefused
     */
    public function send(PublicTextCheck $check, string $text, User $person, ?int $revision = null): void
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH) {
            throw ThreadActionRefused::because('invalid_text', 'Write the text that goes to the public repo.');
        }

        $this->assertMayDecide($check, $person);

        DB::transaction(function () use ($check, $text, $person, $revision): void {
            $child = $this->lockStack($check->to_thread_id);
            $locked = PublicTextCheck::query()->whereKey($check->id)->lockForUpdate()->firstOrFail();

            if ($locked->state === PublicTextCheckState::Sent && $locked->sent_text === $text && ($locked->delivered_at === null || $locked->decided_by_user_id === $person->id)) {
                return;
            }

            if (! $locked->isWaiting()) {
                throw ThreadActionRefused::because('check_decided', 'This text was decided already.');
            }

            if ($revision !== null && $locked->revision !== $revision) {
                throw ThreadActionRefused::because('text_changed', 'Yak changed this text. Read it again.');
            }

            if (! $child->isOpen()) {
                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This sub-thread is closed.');
            }

            $locked->forceFill(['state' => PublicTextCheckState::Sent, 'sent_text' => $text, 'reason' => null, 'decided_by_user_id' => $person->id, 'decided_at' => now()])->save();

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
     * Queues a delivery for each sub-thread with a text that a person sent and that did not arrive, for the sweep that
     * runs every minute. A text sent a moment ago is left to the request that sent it.
     */
    public function queuePending(): void
    {
        $this->pending()->distinct()->pluck('to_thread_id')->each(fn (int $childId) => DeliverPublicTextsJob::dispatch($childId));
    }

    /**
     * Delivers the texts of one sub-thread that did not arrive, in the order they were written.
     */
    public function deliverPending(int $childId): void
    {
        foreach ($this->pending()->where('to_thread_id', $childId)->orderBy('id')->get() as $check) {
            try {
                $this->deliverOnce($check, User::query()->find($check->decided_by_user_id));
            } catch (ThreadActionRefused) {
                // The sub-thread closed or cannot take the text now; the check says so.
            } catch (Throwable $exception) {
                report($exception);
            }
        }
    }

    /**
     * @return Builder<PublicTextCheck>
     */
    private function pending(): Builder
    {
        return PublicTextCheck::query()->where('state', PublicTextCheckState::Sent)->whereNull('delivered_at')->where('decided_at', '<=', now()->subMinute());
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
     * Delivers a sent text that has not arrived. Each kind is repeatable and `delivered_at` comes last, so a repeated
     * press or the sweep delivers what is missing and never a second copy. No transaction is open while the runner,
     * the sandbox or a cache lock is called.
     *
     * @throws ThreadActionRefused
     */
    private function deliverOnce(PublicTextCheck $check, ?User $person): void
    {
        $lock = Cache::lock("public-text-delivery:{$check->id}", 120);

        if (! $lock->get()) {
            throw $this->isBeingDelivered();
        }

        try {
            $check->refresh();

            if ($check->state !== PublicTextCheckState::Sent || $check->delivered_at !== null) {
                return;
            }

            $child = Thread::query()->withoutGlobalScopes()->findOrFail($check->to_thread_id);

            if (! $child->isOpen()) {
                $this->undelivered($check)->update(['state' => PublicTextCheckState::LeftOut]);

                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This sub-thread is closed.');
            }

            if (! $this->canTake($child, $check->kind)) {
                return;
            }

            match ($check->kind) {
                PublicTextCheckKind::Brief => app(ChildSpawner::class)->requestStart($child),
                PublicTextCheckKind::Message => $this->deliverMessage($check, $child, $person),
                PublicTextCheckKind::Rerun => $this->deliverRerun($check, $child, $person),
                PublicTextCheckKind::Answer => $this->deliverAnswer($check, $child, $person),
            };

            $this->undelivered($check)->update(['delivered_at' => now()]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Whether a text can go to the sub-thread now. On a computer only a message has a place to go, the inbox. A text
     * that cannot go stays sent, and the sweep delivers it when the teleport has ended or the block is gone.
     */
    private function canTake(Thread $child, PublicTextCheckKind $kind): bool
    {
        if ($kind === PublicTextCheckKind::Message && $child->owner_side === ThreadOwnerSide::Device) {
            return true;
        }

        return app(ThreadOwnership::class)->yakMayRunTurns($child) && ($kind !== PublicTextCheckKind::Rerun || $child->blocked_reason === null);
    }

    /**
     * The check while its text is sent and not delivered, so a write to it never undoes another delivery.
     *
     * @return Builder<PublicTextCheck>
     */
    private function undelivered(PublicTextCheck $check): Builder
    {
        return PublicTextCheck::query()->whereKey($check->id)->where('state', PublicTextCheckState::Sent)->whereNull('delivered_at');
    }

    /**
     * The text joins the queue of the sub-thread, never a running turn. The queue row carries the key of the check and
     * commits together with the message row, so a repeat finds it and only starts the queue. The inbox of a computer
     * keeps no key and starts nothing, so there the delivery commits with the text.
     */
    private function deliverMessage(PublicTextCheck $check, Thread $child, ?User $person): void
    {
        $from = Thread::query()->withoutGlobalScopes()->findOrFail($check->from_thread_id);
        $text = (string) $check->sent_text;

        $isNew = DB::transaction(function () use ($check, $child, $from, $text, $person): bool {
            $this->lockStack($child->id);

            if ($this->undelivered($check)->lockForUpdate()->first() === null || $this->requestStored($check)) {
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

            if (app(StackMessenger::class)->queue($child, self::MESSAGE_FRAME . "\n\n" . $text, $from, $person, self::sendKey($check)) === null) {
                $this->undelivered($check)->update(['delivered_at' => now()]);
            }

            return true;
        });

        if ($isNew) {
            rescue(fn () => app(StackEvents::class)->recordBetween($from, $child, 'message', $text));
        }

        $this->startRequest($check, $child);
    }

    /**
     * The person approved the text, but Claude gave the answer, so it goes as Claude's. The text replaces the free text of the answer (the first one that had
     * any, else the note), and the chosen options go as they were. Questions that were answered or expired since
     * leave the text out, with the reason on the check.
     *
     * @throws ThreadActionRefused
     */
    private function deliverAnswer(PublicTextCheck $check, Thread $child, ?User $person): void
    {
        if (StepHold::gateClosedFor($child->id)) {
            $this->putBack($check, $child, 'A held step waits for an answer in the sub-thread. Answer it, then send this again.', 'A held step waited for an answer. Send it again.');

            return;
        }

        $held = $check->answers ?? ['answers' => [], 'note' => null];
        $text = (string) $check->sent_text;
        $isPlaced = false;
        $answers = [];

        foreach ($held['answers'] as $id => $answer) {
            if ($answer['other'] !== null) {
                $answer['other'] = $isPlaced ? null : $text;
                $isPlaced = true;
            }

            if ($answer['choices'] !== [] || $answer['other'] !== null) {
                $answers[$id] = $answer;
            }
        }

        $task = $child->headTask();
        $isSubmitted = $task !== null && $person !== null && app(ClarificationAnswerSubmitter::class)->submit($task, $answers, $isPlaced ? null : $text, $person->name, PendingSteeringMessage::AGENT_SOURCE, $person);

        if (! $isSubmitted) {
            $this->undelivered($check)->update(['state' => PublicTextCheckState::LeftOut, 'reason' => 'The questions were answered or expired before this answer was sent.']);
            ThreadPageRevision::bump($check->root_thread_id);

            throw ThreadActionRefused::because('questions_closed', 'These questions were already answered or have expired.');
        }
    }

    /**
     * The request carries the key of the check, so a repeat that finds it only starts it. A sub-thread that cannot
     * take the text now, or whose work was stopped since the person sent it, puts the check back to waiting.
     *
     * @throws ThreadActionRefused
     */
    private function deliverRerun(PublicTextCheck $check, Thread $child, ?User $person): void
    {
        if ($this->requestStored($check)) {
            $this->startRequest($check, $child);

            return;
        }

        if (self::isStoppedSince($child, $check->decided_at)) {
            $this->putBack($check, $child, 'This work was stopped. The text waits until you send it again.', 'The work was stopped. Send it again.');

            return;
        }

        if (! app(StackActions::class)->rerun($child, null, errorText: (string) $check->sent_text, speaker: TurnSpeaker::betweenThreads($person), sendKey: self::sendKey($check))) {
            $this->putBack($check, $child, 'The sub-thread cannot take new work now. Send the text again when it has stopped.', 'The sub-thread was busy. Send it again.');
        }
    }

    /**
     * Puts a text back to waiting, keeps the text the person sent as the waiting text with a short reason for the
     * card, and refuses with the refusal, unless its request exists after all. It holds
     * the lock of a rerun, so no rerun that is going on can still write the request.
     *
     * @throws ThreadActionRefused
     */
    private function putBack(PublicTextCheck $check, Thread $child, string $refusal, string $reason): void
    {
        $lock = StackActions::rerunLock($child);

        if (! $lock->get()) {
            throw $this->isBeingDelivered();
        }

        try {
            if ($this->requestStored($check) || $this->undelivered($check)->update(['state' => PublicTextCheckState::Waiting, 'text' => (string) $check->sent_text, 'revision' => DB::raw('revision + 1'), 'reason' => $reason, 'sent_text' => null, 'decided_by_user_id' => null, 'decided_at' => null]) === 0) {
                return;
            }
        } finally {
            $lock->release();
        }

        ThreadPageRevision::bump($check->root_thread_id);

        throw ThreadActionRefused::because('child_busy', $refusal);
    }

    private function isBeingDelivered(): ThreadActionRefused
    {
        return ThreadActionRefused::because('delivery_running', 'This text is being delivered now. Press again in a moment if it does not arrive.');
    }

    /** The key that the request of a delivery carries. It fits the 36 characters of a send key. */
    public static function sendKey(PublicTextCheck $check): string
    {
        return self::SEND_KEY_PREFIX . $check->id;
    }

    /**
     * Starts the request of the check when the sub-thread is free. Otherwise it stays in the queue, which goes on
     * after the running turn or when a person starts the work again.
     */
    private function startRequest(PublicTextCheck $check, Thread $child): void
    {
        $requestId = PendingSteeringMessage::query()->where('send_key', self::sendKey($check))->value('id');

        if ($requestId !== null) {
            app(QueuedMessageRunner::class)->startNext($child, requestId: $requestId);
        }
    }

    /**
     * Whether the request came from a check and the work was stopped after it was written. The runner asks this under
     * its lock before it starts a request by name, so a stop in between wins.
     */
    public static function holdsRequest(Thread $thread, PendingSteeringMessage $request): bool
    {
        return str_starts_with((string) $request->send_key, self::SEND_KEY_PREFIX) && self::isStoppedSince($thread, $request->created_at);
    }

    /**
     * Whether the stack is stopped, or the queue was paused or the last turn ended without success since `$moment`.
     */
    private static function isStoppedSince(Thread $thread, ?CarbonInterface $moment): bool
    {
        $lastRun = $thread->runs()->latest('id')->first();

        return $moment === null
            || $thread->rootThread()->stack_stopped_at !== null
            || ($thread->queue_paused_at !== null && $thread->queue_paused_at->gte($moment))
            || ($lastRun !== null && $lastRun->turn_state !== TurnState::Completed && $lastRun->finished_at?->gte($moment) === true);
    }

    /**
     * Whether the request of the check exists as a queued request, as a request of a turn or among the drained keys.
     *
     * @phpstan-impure
     */
    private function requestStored(PublicTextCheck $check): bool
    {
        $key = self::sendKey($check);

        return PendingSteeringMessage::query()->where('send_key', $key)->exists()
            || ThreadTurnMessage::query()->where('send_key', $key)->exists()
            || DB::table('drained_send_keys')->where('send_key', $key)->exists();
    }
}
