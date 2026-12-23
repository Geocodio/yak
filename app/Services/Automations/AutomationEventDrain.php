<?php

namespace App\Services\Automations;

use App\Enums\AutomationEventKind;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\AutomationTrigger;
use App\Enums\RepositoryMode;
use App\Models\Automation;
use App\Models\AutomationEvent;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Automations\Events\EventOrigin;
use App\Support\UntrustedFence;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Starts the runs that waiting events ask for once their batch window has passed. Owner: events.
 *
 * One run per automation and repository takes at most 50 events as a fenced JSON payload, and its events are deleted.
 * An automation that is off or no longer listens loses its waiting events, rows older than 7 days are pruned, and
 * at most 500 are kept per automation. Every event thrown away adds to `automations.events_dropped`, which the digest
 * reports and resets.
 */
class AutomationEventDrain
{
    public const int EVENTS_PER_RUN = 50;

    public const int KEEP_PER_AUTOMATION = 500;

    public const int KEEP_DAYS = 7;

    /** Characters of a run's payload, fence included; the runner cuts a payload at this length. */
    private const int PAYLOAD_LIMIT = 16384;

    public function __construct(
        private readonly AutomationRunner $runner,
        private readonly Guardrails $guardrails,
        private readonly EventOrigin $origin,
        private readonly AutomationEvents $events,
    ) {}

    public function drain(): void
    {
        $this->deleteEventsOfAutomationsThatDoNotListen();
        $this->prune();

        Automation::query()
            ->where('is_active', true)
            ->where('trigger', AutomationTrigger::Event->value)
            ->whereHas('events')
            ->get()
            ->each(fn (Automation $automation) => $this->startRuns($automation));
    }

    /**
     * Pausing or switching off, or changing the trigger, throws away what waited.
     */
    private function deleteEventsOfAutomationsThatDoNotListen(): void
    {
        AutomationEvent::query()
            ->whereHas('automation', fn ($automation) => $automation->where('is_active', false)->orWhere('trigger', '!=', AutomationTrigger::Event->value))
            ->delete();
    }

    private function prune(): void
    {
        $old = fn () => AutomationEvent::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS));

        foreach ($old()->selectRaw('automation_id, count(*) as total')->groupBy('automation_id')->get() as $row) {
            AutomationEvents::countDropped((int) $row->automation_id, (int) $row->getAttribute('total'));
        }

        $old()->delete();

        $crowded = AutomationEvent::query()->select('automation_id')->groupBy('automation_id')->havingRaw('count(*) > ?', [self::KEEP_PER_AUTOMATION])->pluck('automation_id');

        foreach ($crowded as $automationId) {
            $oldestToKeep = AutomationEvent::query()->where('automation_id', $automationId)->orderByDesc('id')->skip(self::KEEP_PER_AUTOMATION - 1)->take(1)->value('id');
            $dropped = AutomationEvent::query()->where('automation_id', $automationId)->where('id', '<', $oldestToKeep)->delete();
            AutomationEvents::countDropped((int) $automationId, $dropped);
        }
    }

    private function startRuns(Automation $automation): void
    {
        $waiting = AutomationEvent::query()->where('automation_id', $automation->id)->orderBy('id')->limit(self::KEEP_PER_AUTOMATION)->get();
        $windowEnd = $this->windowEnd($automation);

        foreach ($waiting->groupBy(fn (AutomationEvent $event): string => $this->repositoryOf((string) $event->repository, $automation)) as $repository => $group) {
            $repository = (string) $repository;

            // Each repository waits out its own batch window, so events held back in one repository do not hurry another.
            if ($group->first()?->created_at?->greaterThan($windowEnd) !== false) {
                continue;
            }

            // The card may have lost this repository while the events waited.
            if (! $this->events->covers($automation, $repository)) {
                AutomationEvent::query()->whereKey($group->pluck('id')->all())->delete();
                AutomationEvents::countDropped($automation->id, $group->count());

                continue;
            }

            if (app(AutomationAccess::class)->isNotReadForActor($automation, $repository)) {
                continue;
            }

            // The runner is asked first: a limit or a working run in this repository leaves its events waiting and the batch
            // grows, and the origins of its thread events are read only for a group that may start.
            if ($this->runner->skipReason($automation, AutomationRunReason::Event, $repository) !== null) {
                continue;
            }

            $group = $this->withoutOwnWork($automation, $group);

            if ($group->isEmpty()) {
                continue;
            }

            $batch = $this->fit($group);
            $runs = $this->runner->startFor(
                $automation,
                AutomationRunReason::Event,
                $this->payload($batch),
                $repository,
                triggerDepth: $batch->max('trigger_depth') + 1,
                originAutomationId: $batch->first(fn (AutomationEvent $event): bool => $event->origin_automation_id !== null)?->origin_automation_id,
                originChain: array_values(array_unique($batch->flatMap(fn (AutomationEvent $event): array => $event->origin_chain ?? [])->all())),
                stepsInBackground: true,
            );

            // Limits and a working run were asked about above, and the run now holds the batch in its payload (its steps run
            // in the background on it), so keeping the events would start the same run again every minute.
            AutomationEvent::query()->whereKey($batch->pluck('id')->all())->delete();

            // A run that could not start, or was skipped at the last moment, did nothing with these events.
            if (! collect($runs)->contains(fn (AutomationRun $run): bool => $run->state !== AutomationRunState::Skipped)) {
                AutomationEvents::countDropped($automation->id, $batch->count());
            }
        }
    }

    private function windowEnd(Automation $automation): CarbonInterface
    {
        // The team's event_batch is the default for a card that has not chosen; the card's own choice on the When box wins.
        $batch = $automation->event_trigger['batch'] ?? $this->guardrails->for($automation)['event_batch'];

        return match ($batch) {
            'hour' => now()->subHour(),
            'day' => now()->subDay(),
            default => now(),
        };
    }

    /**
     * A thread is opened, closed or fails before its starter has marked it as the work of a run, so the origin of those
     * events is read again now. What an automation caused itself is dropped, and the rest remembers how deep it is.
     *
     * @param  Collection<int, AutomationEvent>  $events
     * @return Collection<int, AutomationEvent>
     */
    private function withoutOwnWork(Automation $automation, Collection $events): Collection
    {
        $threadKinds = [AutomationEventKind::ThreadOpened, AutomationEventKind::ThreadClosed, AutomationEventKind::ThreadFailed];

        return $events->filter(function (AutomationEvent $event) use ($automation, $threadKinds): bool {
            if (! in_array($event->kind, $threadKinds, true) || ! isset($event->payload['thread_id'])) {
                return true;
            }

            [$originId, $depth, $chain] = $this->origin->forThread(Thread::query()->withoutGlobalScopes()->whereKey($event->payload['thread_id'])->first());

            if ($originId === $automation->id || in_array($automation->id, $chain, true)) {
                $event->delete();

                return false;
            }

            // The origin read now can make the chain deeper than it looked when the event came in.
            if (max($depth, $event->trigger_depth) + 1 > AutomationEvents::MAX_DEPTH) {
                $event->delete();
                $this->events->refuseDepth($automation);

                return false;
            }

            $event->forceFill(['origin_automation_id' => $originId ?? $event->origin_automation_id, 'trigger_depth' => max($depth, $event->trigger_depth), 'origin_chain' => array_values(array_unique([...($event->origin_chain ?? []), ...$chain]))]);

            return true;
        })->values();
    }

    /**
     * The events one run takes: the oldest, at most 50, and as many as fit in a prompt. The rest wait for the next run.
     *
     * @param  Collection<int, AutomationEvent>  $group
     * @return Collection<int, AutomationEvent>
     */
    private function fit(Collection $group): Collection
    {
        $kept = collect();

        foreach ($group->take(self::EVENTS_PER_RUN) as $event) {
            $candidate = $kept->concat([$event]);

            if ($kept->isNotEmpty() && mb_strlen($this->payload($candidate)) > self::PAYLOAD_LIMIT) {
                break;
            }

            $kept = $candidate;
        }

        return $kept;
    }

    /**
     * How many events a run's payload carries, so a run refused after the drain let go of its events still counts them as dropped.
     */
    public static function eventCount(?string $payload): int
    {
        $lines = explode("\n", trim((string) $payload));
        $events = json_decode(implode("\n", array_slice($lines, 1, -1)), true)['events'] ?? null;

        return is_array($events) ? count($events) : 0;
    }

    /**
     * The text a run gets, exactly as it is stored.
     *
     * @param  Collection<int, AutomationEvent>  $events
     */
    private function payload(Collection $events): string
    {
        return UntrustedFence::wrap($this->json($events), 'json');
    }

    /**
     * @param  Collection<int, AutomationEvent>  $events
     */
    private function json(Collection $events): string
    {
        return (string) json_encode(['events' => $events->map(fn (AutomationEvent $event): array => $this->describe($event))->all()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(AutomationEvent $event): array
    {
        return ['kind' => $event->kind->value, 'repository' => $event->repository, 'at' => $event->created_at?->toIso8601String(), 'data' => $event->payload];
    }

    /**
     * An event without a repository runs in the first repository of the automation, or the workspace, so that
     * the run is one and not one per repository.
     */
    private function repositoryOf(string $slug, Automation $automation): string
    {
        $listed = $automation->repositories ?: array_filter([$automation->repository]);

        // An automation with no repositories of its own works in the workspace, whichever repository the event came from.
        if ($listed === [] && $automation->repository_mode !== RepositoryMode::All) {
            return Repository::workspace()->slug;
        }

        return $slug !== '' ? $slug : ($listed[0] ?? Repository::workspace()->slug);
    }
}
