<?php

namespace App\Services;

use App\Channels\RepositoryEntryReply;
use App\Enums\NotificationType;
use App\Enums\RepositoryRole;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\ResearchYakJob;
use App\Jobs\RunYakJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\PublicRepos\PublicRepoSentence;
use App\Services\Threads\PublicRepos\RepositoryMix;
use App\Services\Threads\ThreadFactory;
use Illuminate\Validation\ValidationException;

/**
 * Resolves a repo-clarification reply into a concrete repository and
 * kicks off the agent job. Shared by the Slack thread-reply, Slack
 * interactive button, and Yak web UI entry points so each produces
 * the same behaviour when the initial router couldn't pin down a repo.
 */
class RepoClarificationResolver
{
    /**
     * A task is awaiting an initial repo pick when its repo never got
     * resolved and no agent session has started. In that state, any
     * reply (typed or button) is a repo choice — not a mid-run
     * clarification — so it must resolve the repo and dispatch the
     * agent from scratch rather than resuming a session.
     */
    public static function awaitingRepoChoice(YakTask $task): bool
    {
        return $task->repo === 'unknown' && $task->session_id === null;
    }

    /**
     * @param  list<array{repo: string, role: string}>  $extras
     */
    private static function attachExtras(Thread $thread, array $extras): void
    {
        $taken = [];

        foreach ($extras as $extra) {
            $role = RepositoryRole::from($extra['role']);
            $taken[] = $path = ThreadRepository::sandboxPathFor($extra['repo'], $role, $taken);
            ThreadRepository::query()->create(['thread_id' => $thread->id, 'repo' => $extra['repo'], 'role' => $role, 'sandbox_path' => $path, 'added_by' => 'start']);
        }
    }

    /**
     * Match the reply text against the task's offered repo options,
     * update the task with the resolved repo, and dispatch the agent
     * job. Re-prompts via notification when the reply can't be matched. A picker who cannot open the repository they
     * chose gets the reason instead, and the task keeps waiting.
     */
    public static function resolve(YakTask $task, string $replyText, bool $announcesPublicRepo = true, ?User $picker = null): void
    {
        /** @var list<string> $options */
        $options = $task->clarification_options ?? [];
        $matchedSlug = self::matchSlug($options, $replyText);

        if ($matchedSlug === null) {
            TaskLogger::warning($task, 'Could not match repo from reply', ['reply' => $replyText, 'options' => $options]);
            // Slack renders the options as buttons; Linear has none, so the
            // re-prompt spells them out.
            $reprompt = $task->source === 'linear'
                ? "I didn't recognise that repo. Reply with the number or name of one of these:\n" . self::numberedList($options)
                : "I didn't recognise that repo.";

            SendNotificationJob::dispatch($task, NotificationType::Clarification, $reprompt);

            return;
        }

        $refusal = RepositoryEntryReply::forPick($picker, $matchedSlug);

        if ($refusal !== null) {
            TaskLogger::info($task, 'Repo pick refused', ['entry' => $refusal->entry->value]);
            SendNotificationJob::dispatch($task, NotificationType::Error, $refusal->plain(), personalize: false);

            return;
        }

        if (! self::start($task, $matchedSlug, announcesPublicRepo: $announcesPublicRepo)) {
            TaskLogger::error($task, "Matched repo slug '{$matchedSlug}' not found or inactive");
        }
    }

    /**
     * The repositories a person can pick for a task that waits for one: the options it offered that are
     * still active, or every active repository when it offered none and no agent session has started.
     * The page's question, its answer route and the resolver all read this one list.
     *
     * @return list<string>
     */
    public static function offeredOptions(YakTask $task): array
    {
        /** @var list<string> $active */
        $active = Repository::selectable()->where('is_active', true)->orderBy('slug')->pluck('slug')->all();
        $offered = array_values(array_filter((array) ($task->clarification_options ?? []), 'is_string'));

        if ($offered !== []) {
            return array_values(array_intersect($offered, $active));
        }

        return self::awaitingRepoChoice($task) ? $active : [];
    }

    /**
     * Gives the task the chosen active repository, attaches it to the task's thread and dispatches the
     * agent job. The extra repositories join the thread as `changes` before the job runs. Returns false,
     * changing nothing, when the repository or any extra is not active.
     *
     * @param  list<string>  $extraSlugs
     * @param  bool  $announcesPublicRepo  False when the caller puts the public-repo sentence into its own reply.
     *
     * @throws ValidationException when the repositories may not share a thread
     */
    public static function start(YakTask $task, string $slug, array $extraSlugs = [], bool $announcesPublicRepo = true): bool
    {
        $arranged = app(RepositoryMix::class)->arrange($slug, array_map(
            fn (string $extra): array => ['repo' => $extra, 'role' => RepositoryRole::Changes->value],
            array_values(array_unique(array_diff($extraSlugs, [$slug]))),
        ));
        $repository = Repository::selectable()->where('slug', $arranged['primary'])->where('is_active', true)->first();
        $extras = $arranged['extras'];

        if ($repository === null || Repository::selectable()->where('is_active', true)->whereIn('slug', array_column($extras, 'repo'))->count() !== count($extras)) {
            return false;
        }

        /** @var TaskMode $mode */
        $mode = $task->mode;

        $task->update([
            'repo' => $repository->slug,
            'status' => TaskStatus::Pending,
            'clarification_options' => null,
            'clarification_expires_at' => null,
            'responsible_name' => $task->responsible_name
                ?? app(ResponsiblePersonResolver::class)->resolve(null, $task->author_name, $repository->slug),
        ]);

        $thread = $task->thread;

        if ($thread !== null && ! $thread->hasRepository()) {
            app(ThreadFactory::class)->attachRepository($thread, $repository->slug);
            self::attachExtras($thread, $extras);
        }

        TaskLogger::info($task, "Repo resolved to {$repository->slug}");

        $dispatcher = app(AgentJobDispatcher::class);

        $dispatcher->dispatch($task, $mode === TaskMode::Research ? ResearchYakJob::class : RunYakJob::class);

        $sentence = $announcesPublicRepo && in_array($task->source, ['slack', 'linear'], true) ? PublicRepoSentence::for($task->fresh() ?? $task) : null;

        if ($sentence !== null) {
            SendNotificationJob::dispatch($task, NotificationType::Progress, $sentence, personalize: false);
        }

        return true;
    }

    /**
     * Match the reply text against a list of repo slugs: by number, exact
     * slug, exact name, then substring (longest slug first).
     *
     * @param  list<string>  $options
     */
    public static function matchSlug(array $options, string $replyText): ?string
    {
        $replyNormalized = (string) str($replyText)->lower()->trim()->replaceMatches('/[\s\-_]+/', '-');

        // Three-pass match. The earlier passes guard against the
        // substring trap where "geocodio/laracondb" would otherwise
        // match the shorter "geocodio" repo via str_contains. Order:
        //   1. Exact full-slug match  ("geocodio/laracondb")
        //   2. Exact name-only match  ("laracondb")
        //   3. Substring fallback, longest slug first, so that
        //      "the geocodio website is broken" still resolves to
        //      "geocodio-website" and not "geocodio".
        $normalize = fn (string $s): string => (string) str($s)
            ->lower()
            ->replaceMatches('/[\s\-_]+/', '-');

        $matchedSlug = self::optionByNumber($options, $replyText);

        if ($matchedSlug === null) {
            $matchedSlug = collect($options)->first(
                fn (string $slug) => $normalize($slug) === $replyNormalized,
            );
        }

        if ($matchedSlug === null) {
            $matchedSlug = collect($options)->first(
                fn (string $slug) => $normalize((string) str($slug)->afterLast('/')) === $replyNormalized,
            );
        }

        if ($matchedSlug === null) {
            $sorted = collect($options)
                ->sortByDesc(fn (string $slug) => mb_strlen($slug))
                ->values();

            $matchedSlug = $sorted->first(function (string $slug) use ($replyNormalized, $normalize) {
                $fullNorm = $normalize($slug);
                $nameNorm = $normalize((string) str($slug)->afterLast('/'));

                return str_contains($replyNormalized, $fullNorm)
                    || str_contains($replyNormalized, $nameNorm);
            });
        }

        return $matchedSlug;
    }

    /**
     * A numbered, one-per-line list of repo slugs. Channels without buttons
     * (Linear) show this list so the user can reply with a number.
     *
     * @param  list<string>  $options
     */
    public static function numberedList(array $options): string
    {
        return collect($options)
            ->values()
            ->map(fn (string $slug, int $index): string => ($index + 1) . '. ' . $slug)
            ->implode("\n");
    }

    /**
     * Resolve a reply that is only a number ("2", "2.", "#2") to the
     * 1-based option it points at.
     *
     * @param  list<string>  $options
     */
    private static function optionByNumber(array $options, string $replyText): ?string
    {
        if (preg_match('/^\s*#?\s*(\d+)\s*[.)]?\s*$/', $replyText, $matches) !== 1) {
            return null;
        }

        return $options[(int) $matches[1] - 1] ?? null;
    }
}
