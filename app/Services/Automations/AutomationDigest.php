<?php

namespace App\Services\Automations;

use App\Enums\AutomationEffectKind;
use App\Enums\AutomationRunState;
use App\Http\Resources\AutomationNeedsYouData;
use App\Models\Automation;
use App\Models\AutomationEffect;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The daily digest of the automations of one person, sent by Slack or email. It is built for that person: only the
 * automations they may read and tell, and only the repositories they can open. It holds counts and the names of
 * automations, never what a run wrote, so it is safe to send also when a thread is private or read sensitive data.
 *
 * Dropped events are counted per automation and day (see AutomationEvents::countDropped), so each digest reads its own last day.
 *
 * @phpstan-type DigestContent array{needsYou: int, happened: int, failed: array<string, int>, quiet: array<string, int>, dropped: array<string, int>}
 */
class AutomationDigest
{
    /** What the digest does not count: notes and numbers are no news. */
    private const array QUIET_EFFECTS = [AutomationEffectKind::MemorySaved, AutomationEffectKind::ReadingRecorded, AutomationEffectKind::SuggestionMade];

    public function __construct(private readonly AutomationAccess $access) {}

    /**
     * The automations whose news goes to the person: they made them or are in the tell list.
     *
     * @return Collection<int, Automation>
     */
    public function automationsFor(User $person): Collection
    {
        // One query: every page load asks for the count.
        return Automation::query()->where('is_draft', false)
            ->where(fn (Builder $mine) => $mine->where('created_by_user_id', $person->id)->orWhereJsonContains('tell_user_ids', $person->id))->get()
            ->filter(fn (Automation $automation): bool => $this->access->mayReadDetails($automation, $person) && ! $this->access->namesClosedRepository($automation, $person))
            ->values();
    }

    /**
     * How many things wait for the person in their own automations, on the Automations item of the navigation. What waits
     * in an automation of a teammate shows on the page only.
     */
    public function needsYouCount(User $person): int
    {
        return count(AutomationNeedsYouData::for($this->automationsFor($person), $person));
    }

    /**
     * @return DigestContent
     */
    public function build(User $person, CarbonInterface $since): array
    {
        $mine = $this->automationsFor($person);
        /** @var array<int, Automation> $automations */
        $automations = $mine->keyBy('id')->all();
        $ids = array_keys($automations);
        $openable = Repository::query()->selectable()->where('is_active', true)->pluck('slug')->all();
        $canOpen = fn (?string $repository): bool => $repository === null || (in_array($repository, $openable, true) && $this->access->mayOpenRepository($person, $repository));

        $runs = AutomationRun::query()->whereIn('automation_id', $ids)->where('created_at', '>=', $since)->get()->filter(fn (AutomationRun $run): bool => $canOpen($run->repository));
        $effects = AutomationEffect::query()->with('run')->whereIn('automation_id', $ids)->where('created_at', '>=', $since)->whereNotIn('kind', self::QUIET_EFFECTS)->get()
            ->filter(fn (AutomationEffect $effect): bool => $canOpen($effect->run?->repository))
            ->unique(fn (AutomationEffect $effect): string => $effect->automation_id . '|' . $effect->kind->value);
        $named = fn (AutomationRunState $state): array => $this->countsByName($runs->filter(fn (AutomationRun $run): bool => $run->state === $state), $automations);

        return [
            'needsYou' => count(AutomationNeedsYouData::for($mine, $person)),
            'happened' => $runs->filter(fn (AutomationRun $run): bool => $run->state === AutomationRunState::Result)->count() + $effects->count(),
            'failed' => $named(AutomationRunState::Failed),
            'quiet' => $named(AutomationRunState::Quiet),
            'dropped' => $this->droppedByName($automations, $since),
        ];
    }

    /**
     * @param  DigestContent  $digest
     */
    public function isEmpty(array $digest): bool
    {
        return array_filter($digest) === [];
    }

    /**
     * Plain text that reads the same in Slack and in an email.
     *
     * @param  DigestContent  $digest
     */
    public function text(array $digest): string
    {
        $needs = $digest['needsYou'];
        $lines = ['Your automations: ' . ($needs === 0 ? 'nothing needs you' : "{$needs} " . ($needs === 1 ? 'thing needs' : 'things need') . ' you') . ", {$digest['happened']} happened. " . route('automations.index')];

        foreach (['Failed runs' => $digest['failed'], 'Quiet runs' => $digest['quiet'], 'Dropped events' => $digest['dropped']] as $heading => $counts) {
            if ($counts !== []) {
                array_push($lines, '', $heading, ...array_map(fn (string $name, int $count): string => "- {$name}: {$count}", array_keys($counts), $counts));
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<int, Automation>  $automations
     * @return array<string, int>
     */
    private function droppedByName(array $automations, CarbonInterface $since): array
    {
        $counts = [];

        foreach ($automations as $automation) {
            $dropped = AutomationEvents::droppedSince($automation->id, $since);

            if ($dropped > 0) {
                $counts[$automation->name] = ($counts[$automation->name] ?? 0) + $dropped;
            }
        }

        return $counts;
    }

    /**
     * @param  iterable<AutomationRun>  $runs
     * @param  array<int, Automation>  $automations
     * @return array<string, int>
     */
    private function countsByName(iterable $runs, array $automations): array
    {
        $counts = [];

        foreach ($runs as $run) {
            $name = $automations[$run->automation_id]->name;
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }

        return $counts;
    }
}
