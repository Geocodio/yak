<?php

namespace App\Services\Threads\Secrets;

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Threads\RemoveThreadSecretJob;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The keys people approved for a thread and its sub-threads: granting, ending, and the stand-in a sandbox holds.
 */
class ThreadSecrets
{
    public const string PLACEHOLDER_PREFIX = 'yaksec-';

    public static function rootId(Thread $thread): int
    {
        return $thread->root_thread_id ?? $thread->id;
    }

    /**
     * The keys a thread has now. A key that Claude can see reaches a thread of a public repository only when the person
     * approved it there and read its warning. The same counts for the values that came along with a hidden key, so these
     * models can lack them: never save one.
     *
     * @return Collection<int, ThreadSecret>
     */
    public function activeFor(Thread $thread): Collection
    {
        $isPublic = $thread->hasPublicRepoLimits();

        return ThreadSecret::query()->active()->where('root_thread_id', self::rootId($thread))->orderBy('id')->get()
            ->filter(fn (ThreadSecret $secret): bool => $secret->isHidden() || ! $isPublic || $secret->is_for_public_repos)
            ->each(fn (ThreadSecret $secret) => $isPublic && ! $secret->is_for_public_repos ? $secret->setAttribute('also', null) : null)
            ->values();
    }

    /**
     * The values Claude has seen in this thread family, also of keys a person removed since. They go into the sandbox of
     * the thread, so a public repository gets only the ones approved for it, like in {@see activeFor()}.
     *
     * @return list<string>
     */
    public function seenValues(Thread $thread): array
    {
        return array_values(ThreadSecret::query()->where('root_thread_id', self::rootId($thread))->whereNotNull('value')->orderBy('id')->get()
            ->reject(fn (ThreadSecret $secret): bool => $secret->isHidden() || ($thread->hasPublicRepoLimits() && ! $secret->is_for_public_repos))
            ->flatMap(fn (ThreadSecret $secret): array => [(string) $secret->value, ...array_column(array_filter($secret->also ?? [], fn (array $also): bool => $also['isSecret']), 'value')])
            ->all());
    }

    /**
     * Whether a text or a file would take a key that Claude has seen into a thread that does not know it: that thread would
     * neither hide the key nor stop a push of it. Null is a thread of its own, which knows none.
     */
    public function bringsUnknownKey(string $text, Thread $from, ?Thread $to): bool
    {
        $unknown = $this->unknownIn($from, $to);

        return $unknown !== [] && SandboxSecrets::holdsAny($text, $unknown);
    }

    /**
     * Whether a file can take such a key along unseen: everything but plain text, which {@see bringsUnknownKey()} reads, and
     * pictures without an archive in them. A PDF packs its text. It stops a key that is copied by mistake, not one that
     * somebody disguises: Claude can send a visible key anywhere.
     */
    public function mayHideUnknownKey(string $content, Thread $from, ?Thread $to): bool
    {
        $isText = mb_check_encoding($content, 'UTF-8') && ! str_contains($content, "\0") && ! str_contains(substr($content, 0, 1024), '%PDF-');
        $picture = $isText ? false : @getimagesizefromstring($content);
        $isPicture = $picture !== false && in_array($picture[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true) && ! str_contains($content, "PK\x05\x06");

        return ! $isText && ! $isPicture && $this->unknownIn($from, $to) !== [];
    }

    /**
     * @return list<string>
     */
    private function unknownIn(Thread $from, ?Thread $to): array
    {
        return array_values(array_diff($this->seenValues($from), $to === null ? [] : $this->seenValues($to)));
    }

    public function hadAny(Thread $thread): bool
    {
        return ThreadSecret::query()->where('root_thread_id', self::rootId($thread))->exists();
    }

    /**
     * Whether another person filled one of these variables in the thread family, or has a card open for one. A command has
     * one value for a variable, so the key of the second person would take the place of the first.
     *
     * @param  list<string>  $variables
     */
    public function isNameOfSomebodyElse(Thread $thread, array $variables, int $userId): bool
    {
        $rootId = self::rootId($thread);

        return $this->isSharedBySomebodyElse($rootId, $variables, $userId) || ThreadSecretRequest::query()
            ->where('state', 'open')->where('user_id', '!=', $userId)
            ->whereHas('thread', fn ($query) => $query->withoutGlobalScopes()->where(fn ($family) => $family->whereKey($rootId)->orWhere('root_thread_id', $rootId)))
            ->get()->contains(fn (ThreadSecretRequest $card): bool => array_intersect($card->variables(), $variables) !== []);
    }

    /**
     * @param  list<string>  $variables
     */
    private function isSharedBySomebodyElse(int $rootId, array $variables, int $userId): bool
    {
        return ThreadSecret::query()->active()->where('root_thread_id', $rootId)->where('user_id', '!=', $userId)->get()
            ->contains(fn (ThreadSecret $secret): bool => array_intersect($secret->variables(), $variables) !== []);
    }

    /**
     * What the sandbox gets instead of a hidden key. It is worth nothing outside this container: the broker only swaps it
     * for the address of the container it was made for. The same key gives the same stand-in, so a program that still runs keeps working.
     */
    public static function placeholder(ThreadSecret $secret, string $container): string
    {
        $mac = hash_hmac('sha256', "thread-secret|{$secret->id}|{$container}", (string) config('app.key'), true);

        return self::PLACEHOLDER_PREFIX . rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    /**
     * Grants what the person chose on an open card, and ends their earlier key with the same name. Null when somebody
     * declined the card, or the thread closed, while the key was on its way.
     *
     * @param  list<array{variable: string, value: string, isSecret: bool}>  $also
     *
     * @throws ThreadActionRefused when another person shared a key with this name meanwhile
     */
    public function grant(ThreadSecretRequest $card, #[\SensitiveParameter] string $value, #[\SensitiveParameter] array $also = []): ?ThreadSecret
    {
        $rootId = self::rootId(Thread::query()->withoutGlobalScopes()->findOrFail($card->thread_id));

        return DB::transaction(function () use ($card, $value, $also, $rootId): ?ThreadSecret {
            // Two people can approve at the same moment: the second one waits here and then sees the key of the first. It
            // comes before every plain read, because MariaDB answers those from the state at the first of them.
            Thread::query()->withoutGlobalScopes()->whereKey($rootId)->lockForUpdate()->first(['id']);
            $stored = ThreadSecretRequest::query()->lockForUpdate()->find($card->id);
            $approval = $stored?->approval;
            $thread = $stored === null ? null : Thread::query()->withoutGlobalScopes()->find($stored->thread_id);

            if ($stored === null || $approval === null || $stored->state !== 'open' || $thread === null || ! $thread->isOpen()) {
                return null;
            }

            if ($this->isSharedBySomebodyElse($rootId, $stored->variables(), $stored->user_id)) {
                throw ThreadActionRefused::because('secret_name_taken', "Somebody else shared a key as {$stored->variable} in this thread meanwhile. Decline this card, and Claude can ask you again with another name.");
            }

            ThreadSecret::query()->active()->where('root_thread_id', $rootId)->where('variable', $stored->variable)->where('user_id', $stored->user_id)->get()
                ->each(fn (ThreadSecret $earlier) => $this->end($earlier, $earlier->user));

            $secret = ThreadSecret::query()->create([
                'root_thread_id' => $rootId,
                'user_id' => $stored->user_id,
                'variable' => $stored->variable,
                'label' => $stored->label,
                'source' => $approval['source'],
                'value' => $value,
                'also' => $also === [] ? null : $also,
                'hosts' => $approval['hosts'],
                // Claude may already have read a visible key, so it cannot count for one person's messages only.
                'audience' => $approval['hosts'] === [] ? 'thread' : $approval['audience'],
                'is_for_public_repos' => $thread->hasPublicRepoLimits(),
            ]);
            $stored->forceFill(['state' => 'done', 'approval' => null])->save();

            return $secret;
        });
    }

    public function end(ThreadSecret $secret, ?User $by): void
    {
        $secret->forceFill([
            'ended_at' => $secret->ended_at ?? now(),
            'ended_by_user_id' => $secret->ended_by_user_id ?? $by?->id,
            ...($secret->isHidden() ? ['value' => null, 'also' => null] : []),
        ])->save();
    }

    /**
     * A closed thread asks for nothing, and a closed main thread ends the keys of its family.
     */
    public function threadClosed(Thread $thread): void
    {
        ThreadSecretRequest::query()->where('thread_id', $thread->id)->where('state', 'open')->update(['state' => 'ended', 'approval' => null]);

        if ($thread->isRoot()) {
            ThreadSecret::query()->active()->where('root_thread_id', $thread->id)->get()->each(fn (ThreadSecret $secret) => $this->end($secret, null));
        }

    }

    /**
     * Ends the keys of a person who deletes their account. A visible one is still recognised: Claude has seen it.
     */
    public function personLeaves(User $person): void
    {
        $secrets = ThreadSecret::query()->active()->where('user_id', $person->id)->get();
        $secrets->each(fn (ThreadSecret $secret) => $this->end($secret, $person));
        $secrets->pluck('root_thread_id')->unique()->each(fn (int $rootThreadId) => RemoveThreadSecretJob::dispatch($rootThreadId));
    }

    /**
     * Deletes the values of families that closed before this moment, when the stored Claude sessions go too. Until then a
     * thread can open again with a session that still holds a visible key. A sandbox that stays has work that is not on
     * GitHub yet, and its push must still be checked for the keys.
     */
    public function forgetClosedBefore(CarbonInterface $moment): void
    {
        $withSandbox = Thread::query()->withoutGlobalScopes()->whereNotIn('sandbox_state', [ThreadSandboxState::None, ThreadSandboxState::Destroyed]);
        $closed = Thread::query()->withoutGlobalScopes()->where('status', ThreadStatus::Closed)->where('closed_at', '<', $moment)
            ->whereNotIn('id', $withSandbox->clone()->select('id'))
            ->whereNotIn('id', $withSandbox->clone()->whereNotNull('root_thread_id')->select('root_thread_id'));

        ThreadSecret::query()->whereNotNull('value')->whereIn('root_thread_id', $closed->select('id'))->update(['value' => null, 'also' => null]);
    }
}
