<?php

namespace App\Channels;

use App\DataTransferObjects\RepoDetectionResult;
use App\Enums\RepositoryEntry;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;

/**
 * Why Yak will not start work for somebody in Slack, Linear or email, in the words it answers with. The same three
 * sentences go out on every channel. A closed repository reads like one that does not exist, and is named only when the
 * person named it.
 */
final readonly class RepositoryEntryReply
{
    private function __construct(public RepositoryEntry $entry, public ?string $slug) {}

    /**
     * The reason that keeps the sender out of what the detection chose, or null when they may ask. A detection that
     * chose nothing yet is checked against the first repository it would have offered.
     */
    public static function refusalFor(?User $sender, RepoDetectionResult $detection): ?self
    {
        if ($detection->notFound !== null) {
            return self::forUnknownName($sender, $detection->notFound);
        }

        $named = $detection->repositories->pluck('slug')->all();
        $probe = $named !== [] ? $named : [
            ($detection->options->first() ?? Repository::selectable()->where('is_active', true)->orderBy('slug')->first())?->slug,
        ];

        foreach (array_filter($probe) as $slug) {
            $reply = self::forPick($sender, (string) $slug, $named !== []);

            if ($reply !== null) {
                return $reply;
            }
        }

        return null;
    }

    /**
     * What somebody hears who named a repository that they cannot open or that Yak does not have. Both sound the same, also
     * while GitHub does not answer: then nobody can open anything.
     */
    private static function forUnknownName(?User $person, string $name): self
    {
        $people = app(RepositoryPeople::class);

        return new self(match (true) {
            $person === null => RepositoryEntry::NoAccount,
            ! $person->hasLinkedGitHub() => RepositoryEntry::GitHubNotConnected,
            in_array($people->stateFor($person, $people->newestRead()), ['reading', 'unreachable'], true) => RepositoryEntry::NotReadYet,
            default => RepositoryEntry::Closed,
        }, $name);
    }

    /**
     * The reason that keeps a person out of the repository they picked or named, or null when they may use it.
     */
    public static function forPick(?User $person, string $slug, bool $isNamed = true): ?self
    {
        $entry = app(RepositoryPeople::class)->entry($person, $slug);

        return $entry === RepositoryEntry::Open ? null : new self($entry, $isNamed ? $slug : null);
    }

    /**
     * Whether a reply into an existing thread of Yak is taken in: the person sees the thread, which includes the
     * repository rule, or without a thread opens the repository of the task.
     */
    public static function mayReply(?User $replier, YakTask $task): bool
    {
        $thread = $task->thread_id === null ? null : Thread::query()->withoutGlobalScopes()->find($task->thread_id);

        if ($replier !== null && $thread !== null) {
            return app(ThreadAccess::class)->canSee($replier, $thread);
        }

        return app(RepositoryPeople::class)->entry($replier, (string) $task->repo) === RepositoryEntry::Open;
    }

    /**
     * What somebody hears who spoke to Yak in a thread whose repository they cannot use, or null when the repository is
     * not the reason. They see the thread in the channel already, so this tells them nothing new about it.
     */
    public static function toReply(?User $replier, YakTask $task): ?string
    {
        $refusal = self::forPick($replier, (string) $task->repo, isNamed: false);

        return match (true) {
            $refusal === null => null,
            $refusal->entry === RepositoryEntry::Closed => 'You cannot open the repository of this thread on GitHub, so I cannot take your message.',
            default => $refusal->slack(),
        };
    }

    /** Whether the person needs to connect GitHub, so a button or link helps. */
    public function needsGitHub(): bool
    {
        return in_array($this->entry, [RepositoryEntry::NoAccount, RepositoryEntry::GitHubNotConnected], true);
    }

    public function connectUrl(): string
    {
        return route('settings.github.connect');
    }

    public function plain(): string
    {
        return $this->sentence("Connect GitHub at {$this->connectUrl()}");
    }

    public function slack(): string
    {
        return $this->sentence("<{$this->connectUrl()}|Connect GitHub>");
    }

    private function sentence(string $connect): string
    {
        return match ($this->entry) {
            RepositoryEntry::NoAccount, RepositoryEntry::GitHubNotConnected => "I need to know who you are on GitHub before I can start. {$connect}, then send your request again.",
            RepositoryEntry::NotReadYet => 'GitHub does not answer, so I cannot check your access. Send this again in a few minutes.',
            default => $this->slug === null
                ? 'I cannot find a repository among the ones that you can open on GitHub.'
                : "I cannot find {$this->slug} among the repositories that you can open on GitHub.",
        };
    }
}
