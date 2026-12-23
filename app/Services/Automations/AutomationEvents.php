<?php

namespace App\Services\Automations;

use App\Enums\AutomationEventKind;
use App\Enums\AutomationTrigger;
use App\Enums\RepositoryMode;
use App\Jobs\Automations\TellAutomationCreatorJob;
use App\Jobs\ResolveEventPathsJob;
use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\Repository;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Takes in the events that automations may wait for: matches each one against the automations that listen, once, at
 * write time, and keeps one row per automation. Never calls outside services. The drain starts the runs.
 *
 * `event_trigger` of an automation: {kinds: list<string>, batch: each|hour|day, filters: {authors?, labels?, paths?, jobs?}}.
 * A filter that is empty or missing lets everything through. Filters read these keys of the payload: `author`,
 * `labels`, `job` and `paths`. Repository scope comes from `repository_mode` and `repositories`.
 */
class AutomationEvents
{
    /** A run caused by a run caused by a run caused by a run is the last; a fourth link is refused. */
    public const int MAX_DEPTH = 3;

    private const int TEXT_LIMIT = 1000;

    /**
     * Called once at each source. Costs one query when no automation waits.
     *
     * @param  array<string, mixed>  $payload  facts of the event; text in it came from outside
     * @param  string  $dedupeKey  the same event from the same source has the same key
     * @param  int|null  $originAutomationId  the automation whose work caused the event; it never wakes itself
     * @param  int  $triggerDepth  how deep in a chain of automations the work that caused the event was; 0 for a person's
     * @param  int|null  $onlyForPrivateOwnerId  the event is private to this person: only their private automations take it
     * @param  list<int>  $originChain  every automation the chain of work came through; none of them takes the event
     * @return int how many automations took it now (a `paths` filter that needs GitHub is decided later, in a job)
     */
    public function record(AutomationEventKind $kind, ?string $repository, array $payload, string $dedupeKey, ?int $originAutomationId = null, int $triggerDepth = 0, ?int $onlyForPrivateOwnerId = null, array $originChain = []): int
    {
        $originChain = array_values(array_unique(array_filter([...$originChain, $originAutomationId])));
        // Filters see every path of a push; only the copy that is stored and shown to the agent is cut.
        $full = $payload;
        $payload = $this->clip($payload);
        $taken = 0;

        foreach ($this->listeners() as $automation) {
            $isDeniedPrivate = $onlyForPrivateOwnerId !== null && (! $automation->is_private || $automation->created_by_user_id !== $onlyForPrivateOwnerId);

            if ($isDeniedPrivate || $automation->id === $originAutomationId || ! $this->matches($automation, $kind, $repository, $full, hasPathsPending: true)) {
                continue;
            }

            if (in_array($automation->id, $originChain, true)) {
                $this->refuseLoop($automation);

                continue;
            }

            if ($triggerDepth + 1 > self::MAX_DEPTH) {
                $this->refuseDepth($automation);

                continue;
            }

            if ($this->needsPathLookup($automation, $kind, $payload)) {
                ResolveEventPathsJob::dispatch($automation->id, $kind->value, $repository, $payload, $dedupeKey, $originAutomationId, $triggerDepth, $originChain);

                continue;
            }

            $taken += $this->store($automation, $kind, $repository, $payload, $dedupeKey, $originAutomationId, $triggerDepth, $originChain);
        }

        return $taken;
    }

    /**
     * Keeps one event for one automation. A second event with the same key is ignored.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<int>  $originChain
     */
    public function store(Automation $automation, AutomationEventKind $kind, ?string $repository, array $payload, string $dedupeKey, ?int $originAutomationId, int $triggerDepth, array $originChain = []): int
    {
        return AutomationEvent::query()->insertOrIgnore([
            'automation_id' => $automation->id,
            'kind' => $kind->value,
            'repository' => $repository,
            'payload' => json_encode($payload),
            'dedupe_key' => sha1($kind->value . '|' . $dedupeKey),
            'origin_automation_id' => $originAutomationId,
            'trigger_depth' => $triggerDepth,
            'origin_chain' => $originChain === [] ? null : json_encode($originChain),
            'created_at' => now(),
        ]);
    }

    /**
     * Whether the automation waits for this event. With `$hasPathsPending` the `paths` filter is not judged when the
     * payload has no paths yet (a pull request: its files need GitHub, so a job asks later).
     *
     * @param  array<string, mixed>  $payload
     */
    public function matches(Automation $automation, AutomationEventKind $kind, ?string $repository, array $payload, bool $hasPathsPending = false): bool
    {
        $trigger = $automation->event_trigger ?? [];

        if (! in_array($kind->value, (array) ($trigger['kinds'] ?? []), true) || ! $this->isInScope($automation, $repository)) {
            return false;
        }

        $filters = (array) ($trigger['filters'] ?? []);
        $isPathsPending = $hasPathsPending && $this->canLookUpPaths($kind, $payload);

        return $this->anyOf($filters['authors'] ?? [], [(string) ($payload['author'] ?? '')])
            && $this->anyOf($filters['labels'] ?? [], (array) ($payload['labels'] ?? []))
            && $this->anyOf($filters['jobs'] ?? [], [(string) ($payload['job'] ?? '')])
            && ($isPathsPending || $this->anyOf($filters['paths'] ?? [], (array) ($payload['paths'] ?? []), isGlob: true));
    }

    /**
     * @return array<int, Automation>
     */
    private function listeners(): array
    {
        return Automation::query()->where('is_active', true)->where('trigger', AutomationTrigger::Event->value)->get()->all();
    }

    /**
     * Whether the automation still works in the repository, as its card says now.
     */
    public function covers(Automation $automation, ?string $repository): bool
    {
        return $this->isInScope($automation, $repository);
    }

    private function isInScope(Automation $automation, ?string $repository): bool
    {
        $slugs = $automation->repositories ?: array_filter([$automation->repository]);

        $access = app(AutomationAccess::class);

        // A repository that the person it acts for cannot open is left out, as an inactive one is. Its events wait while
        // Yak has not read yet who can open it.
        if (! $access->actorCanOpen($automation, $repository) && ! $access->isNotReadForActor($automation, $repository)) {
            return false;
        }

        // All means the repositories that are on in Yak, the same ones a run of the card would start in. An event of no
        // repository, or of the workspace, still reaches it.
        if ($automation->repository_mode === RepositoryMode::All) {
            return $repository === null || $repository === Repository::WORKSPACE_SLUG
                || Repository::query()->selectable()->where('slug', $repository)->where('is_active', true)->exists();
        }

        // An automation in list mode with no repositories listens nowhere; one without a mode works in the workspace.
        if ($slugs === []) {
            return $automation->repository_mode !== RepositoryMode::List;
        }

        return $repository !== null && in_array($repository, $slugs, true);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function needsPathLookup(Automation $automation, AutomationEventKind $kind, array $payload): bool
    {
        return ((array) (($automation->event_trigger['filters'] ?? [])['paths'] ?? [])) !== [] && $this->canLookUpPaths($kind, $payload);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canLookUpPaths(AutomationEventKind $kind, array $payload): bool
    {
        return ! array_key_exists('paths', $payload) && isset($payload['number'])
            && in_array($kind, [AutomationEventKind::PullRequestMerged, AutomationEventKind::PullRequestClosedUnmerged, AutomationEventKind::PullRequestOpened, AutomationEventKind::PullRequestChangesRequested, AutomationEventKind::PullRequestReviewSubmitted], true);
    }

    /**
     * Counts events an automation threw away: in its running total, and in a count per day that the digest reads, so each
     * person's digest says what was dropped in its own last day without resetting anything for the others.
     */
    public static function countDropped(int $automationId, int $count): void
    {
        if ($count <= 0) {
            return;
        }

        Automation::query()->whereKey($automationId)->increment('events_dropped', $count);
        $key = self::droppedKey($automationId, now()->format('Y-m-d-H'));
        Cache::add($key, 0, now()->addDays(3));
        Cache::increment($key, $count);
    }

    /**
     * How many events the automation dropped after the hour of `$since`, until now. Counts are kept per hour, and the hour a
     * digest went out in belongs to that digest, so a count is read once and a digest misses at most the minutes after it.
     */
    public static function droppedSince(int $automationId, CarbonInterface $since): int
    {
        $total = 0;

        for ($hour = $since->toImmutable()->startOfHour()->addHour(); $hour->lessThanOrEqualTo(now()); $hour = $hour->addHour()) {
            $total += (int) Cache::get(self::droppedKey($automationId, $hour->format('Y-m-d-H')), 0);
        }

        return $total;
    }

    private static function droppedKey(int $automationId, string $hour): string
    {
        return "automation-events-dropped:{$automationId}:{$hour}";
    }

    /**
     * A chain of automations that wakes automations too deep is refused, counted as dropped, and the owner is told once a day.
     */
    public function refuseDepth(Automation $automation): void
    {
        self::countDropped($automation->id, 1);

        if (Cache::add("automation-event-depth:{$automation->id}", true, now()->addDay())) {
            TellAutomationCreatorJob::dispatch($automation->id, 'did not run on an event. It would be the ' . (self::MAX_DEPTH + 1) . 'th automation in a row that woke the next one, so Yak stopped the chain.');
        }
    }

    /**
     * An automation that is already in the chain of work that caused the event is refused, so a loop of automations
     * ends at the first repeat. Counted as dropped; the owner is told once a day.
     */
    private function refuseLoop(Automation $automation): void
    {
        self::countDropped($automation->id, 1);

        if (Cache::add("automation-event-loop:{$automation->id}", true, now()->addDay())) {
            TellAutomationCreatorJob::dispatch($automation->id, 'did not run on an event. Its own earlier work led to this event through other automations, so Yak stopped the loop.');
        }
    }

    /**
     * @param  list<string>|mixed  $wanted  empty means any
     * @param  array<mixed>  $actual
     */
    private function anyOf(mixed $wanted, array $actual, bool $isGlob = false): bool
    {
        $wanted = (array) $wanted;

        if ($wanted === []) {
            return true;
        }

        foreach ($actual as $value) {
            foreach ($wanted as $pattern) {
                if ($isGlob ? Str::is((string) $pattern, (string) $value) : strcasecmp((string) $pattern, (string) $value) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Text that came from outside is cut, so a long issue body cannot fill the table or a prompt.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private function clip(array $payload): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_string($value) => Str::limit($value, self::TEXT_LIMIT, '...'),
            is_array($value) => $this->clip(array_slice($value, 0, 100, preserve_keys: ! array_is_list($value))),
            default => $value,
        }, $payload);
    }
}
