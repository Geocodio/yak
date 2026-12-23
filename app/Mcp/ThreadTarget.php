<?php

namespace App\Mcp;

use App\Enums\PublicTextCheckKind;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Support\Facades\Gate;

/**
 * Finds the thread a tool names and runs the checks the dashboard runs. An unknown thread and one the person may not
 * see give the same sentence, so a reference never confirms that a private thread exists.
 */
class ThreadTarget
{
    public const string NOT_FOUND = 'There is no thread with that id that you may read.';

    public static function find(mixed $reference): ?Thread
    {
        return is_string($reference) ? Thread::query()->withoutGlobalScopes()->where('public_id', $reference)->first() : null;
    }

    /**
     * @throws ToolRefused
     */
    public static function view(ToolCaller $caller, string $reference): Thread
    {
        $target = self::find($reference);

        if ($target === null || ($caller->person === null ? ! ThreadReadAccess::mayRead(null, $caller->thread, $target) : ! Gate::forUser($caller->person)->allows('view', $target))) {
            throw new ToolRefused(self::NOT_FOUND);
        }

        return $target;
    }

    /**
     * A thread whose text may go into the calling thread.
     *
     * @throws ToolRefused
     */
    public static function read(ToolCaller $caller, string $reference): Thread
    {
        $target = self::find($reference);

        if ($target === null || ! ThreadReadAccess::mayRead($caller->person, $caller->thread, $target)) {
            throw new ToolRefused(self::NOT_FOUND);
        }

        if ($caller->thread !== null && ! app(ConnectionSensitivity::class)->carryInto($caller->thread, $target, $caller->person, $caller->thread->runs()->max('id'))) {
            throw new ToolRefused(self::NOT_FOUND);
        }

        if ($caller->thread !== null && self::isIdeaText($target, $caller->thread)) {
            self::rememberIdeaText($target, $caller->thread);
        }

        return $target;
    }

    /**
     * A thread the person may steer.
     *
     * @throws ToolRefused
     */
    public static function drive(ToolCaller $caller, string $reference): Thread
    {
        $person = $caller->requirePerson();
        $target = self::view($caller, $reference);

        if (! Gate::forUser($person)->allows('drive', $target)) {
            throw new ToolRefused('You may not steer that thread. Ask somebody who has access to it to do this.');
        }

        return $target;
    }

    /**
     * Text of the calling thread goes into `$target`: the sensitive connections the caller read bind the target first. Text
     * of an idea, or into one, goes only where everybody who sees the target can open the repositories behind it, as when a
     * thread is read. The target remembers them, and asks its owner again when readers of its pull requests cannot.
     *
     * @throws ToolRefused
     */
    public static function carryFromCaller(ToolCaller $caller, Thread $target): void
    {
        $isIdeaText = $caller->thread !== null && self::isIdeaText($caller->thread, $target);

        if ($isIdeaText) {
            $able = User::query();
            app(RepositoryPeople::class)->scopePeopleOfThread($able, $caller->thread);

            if (app(ThreadAccess::class)->peopleWhoCanSee($target)->whereNotIn('users.id', $able->select('users.id'))->exists()) {
                throw new ToolRefused('Not everybody who sees that thread can open the repositories of this one on GitHub, so its text may not go there. Ask a person to do this from the thread page.');
            }
        }

        if ($caller->thread !== null && ! $caller->thread->is($target) && ! app(ConnectionSensitivity::class)->carryInto($target, $caller->thread, $caller->person, $caller->thread->runs()->max('id'))) {
            throw new ToolRefused('This thread read a sensitive connection, so its text may not go into that thread. Ask a person to do this from the thread page.');
        }

        if ($isIdeaText) {
            self::rememberIdeaText($caller->thread, $target);
        }
    }

    /**
     * Whether text between two families comes from an idea or goes into one. A build and whatever else holds text of an
     * idea counts as well: it goes on into pull requests, whose readers Yak cannot see.
     */
    private static function isIdeaText(Thread $from, Thread $to): bool
    {
        return ! $from->rootThread()->is($to->rootThread())
            && ($to->rootThread()->is_idea || $from->rootThread()->is_idea || app(RepositoryPeople::class)->readsOf($from) !== []);
    }

    private static function rememberIdeaText(Thread $from, Thread $into): void
    {
        $people = app(RepositoryPeople::class);
        $known = $people->readsOf($into);
        $people->rememberReads($into, $from);

        // Text of repositories that the owner already agreed to asks nothing new.
        if (array_diff($people->readsOf($into), $known) !== [] && $people->closedToPullRequestReaders($into) !== []) {
            ThreadPublishGuard::askAgain($into);
        }
    }

    /**
     * The last step before free text of the calling thread reaches `$target`, after every other refusal: the sensitive
     * connections bind the target, then text from a thread without limits to a public thread waits for a person, as in
     * a stack. Returns the sentence to answer when the text waits, null when the caller delivers it. An answer to
     * clarification questions waits as an Answer check that carries the chosen options.
     *
     * @param  array{answers: array<string, array{choices: list<string>, other: string|null}>, note: string|null}|null  $answers
     *
     * @throws ToolRefused
     */
    public static function carryTextFromCaller(ToolCaller $caller, Thread $target, string $text, PublicTextCheckKind $kind = PublicTextCheckKind::Message, ?array $answers = null): ?string
    {
        self::carryFromCaller($caller, $target);

        $checks = app(PublicTextChecks::class);

        if ($caller->thread === null || ! $checks->isNeeded($caller->thread, $target)) {
            return null;
        }

        $checks->ask($caller->thread, $target, $kind, $text, $answers);

        return PublicTextChecks::waitingSentence($target->repo);
    }
}
