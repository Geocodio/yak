<?php

namespace App\Services\Stacks;

use App\DataTransferObjects\TurnSpeaker;
use App\Enums\PublicTextCheckKind;
use App\Enums\PublicTextCheckState;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadTitleSource;
use App\Exceptions\ThreadActionRefused;
use App\Models\PublicTextCheck;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\ThreadPlanPart;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\ThreadRequesters;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
     * Stores text for a person to read. A new brief replaces the brief that still waits for the same sub-thread.
     */
    public function ask(Thread $from, Thread $to, PublicTextCheckKind $kind, string $text): PublicTextCheck
    {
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
     * Puts the new text of a part in the place of the brief that still waits. A brief that was sent stays as it is.
     */
    public function refreshBrief(Thread $from, Thread $child, string $title, string $brief): void
    {
        if ($this->briefIsWaiting($child->id)) {
            $this->ask($from, $child, PublicTextCheckKind::Brief, "{$title}\n\n{$brief}");
        }
    }

    /**
     * Records a brief that a person wrote with their own hands, so the sub-thread may start at once.
     */
    public function recordPersonBrief(Thread $from, Thread $to, string $text, User $person): void
    {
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
        ]);
    }

    /**
     * Whether the sub-thread may start. Only a sub-thread whose brief a person sent, or that needs no check, may.
     */
    public function briefIsSent(Thread $child): bool
    {
        $parent = $child->isChild() ? Thread::query()->withoutGlobalScopes()->find($child->parent_thread_id) : null;

        if ($parent !== null && ! $this->isNeeded($parent, $child)) {
            return true;
        }

        return $parent === null || PublicTextCheck::query()->where('to_thread_id', $child->id)->where('kind', PublicTextCheckKind::Brief)->where('state', PublicTextCheckState::Sent)->exists();
    }

    /**
     * Sends the text that the person read, once. A second press with the same text answers as done; any other second
     * press, or one after the text was left out, is refused.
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

        $isNew = DB::transaction(function () use ($check, $text, $person): bool {
            $locked = PublicTextCheck::query()->whereKey($check->id)->lockForUpdate()->firstOrFail();

            if ($locked->state === PublicTextCheckState::Sent && $locked->decided_by_user_id === $person->id && $locked->sent_text === $text) {
                return false;
            }

            if (! $locked->isWaiting()) {
                throw ThreadActionRefused::because('check_decided', 'This text was decided already.');
            }

            $child = Thread::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($locked->to_thread_id);

            if (! $child->isOpen()) {
                throw ThreadActionRefused::because(ThreadActionRefused::THREAD_CLOSED, 'This sub-thread is closed.');
            }

            $locked->forceFill(['state' => PublicTextCheckState::Sent, 'sent_text' => $text, 'decided_by_user_id' => $person->id, 'decided_at' => now()])->save();

            if ($locked->kind === PublicTextCheckKind::Brief) {
                $this->storeBrief($child, $text, $person);
            }

            $check->setRawAttributes($locked->getAttributes(), true);

            return true;
        });

        if (! $isNew) {
            return;
        }

        $this->deliver($check->refresh(), $text, $person);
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
     * Closes the checks that wait for a thread that closes: the ones sent to it, and every one of a stack whose main
     * thread closes. Nobody has decided them.
     */
    public function closeWaitingFor(Thread $thread): void
    {
        PublicTextCheck::query()
            ->where('state', PublicTextCheckState::Waiting)
            ->where(fn ($query) => $query->where('to_thread_id', $thread->id)->orWhere('from_thread_id', $thread->id)->orWhere('root_thread_id', $thread->id))
            ->update(['state' => PublicTextCheckState::LeftOut, 'decided_at' => now()]);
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

    private function deliver(PublicTextCheck $check, string $text, User $person): void
    {
        $child = Thread::query()->withoutGlobalScopes()->findOrFail($check->to_thread_id);

        match ($check->kind) {
            PublicTextCheckKind::Brief => app(ChildSpawner::class)->requestStart($child),
            PublicTextCheckKind::Message => $this->deliverMessage($check, $child, $text, $person),
            PublicTextCheckKind::Rerun => $this->deliverRerun($check, $child, $text, $person),
        };
    }

    private function deliverMessage(PublicTextCheck $check, Thread $child, string $text, User $person): void
    {
        $from = Thread::query()->withoutGlobalScopes()->findOrFail($check->from_thread_id);

        $message = StackThreadMessage::query()->create([
            'root_thread_id' => $check->root_thread_id,
            'from_thread_id' => $from->id,
            'to_thread_id' => $child->id,
            'kind' => StackThreadMessageKind::Message,
            'text' => $text,
        ]);
        app(StackEvents::class)->recordBetween($from, $child, 'message', $text);
        app(StackMessenger::class)->deliver($child, self::MESSAGE_FRAME . "\n\n" . $text, $from, $person);
        $message->forceFill(['delivered_at' => now()])->save();
    }

    /**
     * A sub-thread that works again by now cannot take the text: it goes back to waiting, so nothing is lost.
     */
    private function deliverRerun(PublicTextCheck $check, Thread $child, string $text, User $person): void
    {
        if (app(StackActions::class)->rerun($child, null, errorText: $text, speaker: TurnSpeaker::betweenThreads($person))) {
            return;
        }

        PublicTextCheck::query()->whereKey($check->id)->update(['state' => PublicTextCheckState::Waiting, 'sent_text' => null, 'decided_by_user_id' => null, 'decided_at' => null]);

        throw ThreadActionRefused::because('child_busy', 'The sub-thread cannot take new work now. Send the text again when it has stopped.');
    }
}
