<?php

namespace App\Services\Automations;

use App\Enums\AutomationDraftState;
use App\Enums\AutomationEffectKind;
use App\Enums\AutomationRunState;
use App\Enums\AutomationSuggestionState;
use App\Http\Resources\AutomationBoard\BoardRunsData;
use App\Models\Automation;
use App\Models\AutomationDraft;
use App\Models\AutomationEffect;
use App\Models\AutomationEvent;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

/**
 * The daily digest of the automations of one person. It is built for that person: only the automations they may read
 * and tell, only the repositories they can open, and a thread link only for the threads they may see.
 *
 * Dropped events are counted per automation and day (see AutomationEvents::countDropped), so each digest reads its own last day.
 */
class AutomationDigest
{
    /** What the effects of the digest do not list: notes and numbers are no news. */
    private const array QUIET_EFFECTS = [AutomationEffectKind::MemorySaved, AutomationEffectKind::ReadingRecorded, AutomationEffectKind::SuggestionMade];

    private const int LINK_DAYS = 7;

    public function __construct(private readonly AutomationAccess $access, private readonly ThreadAccess $threads) {}

    /**
     * The automations whose news goes to the person: they made them or are in the tell list.
     *
     * @return Collection<int, Automation>
     */
    public function automationsFor(User $person): Collection
    {
        return $this->access->visibleTo(Automation::query()->where('is_draft', false), $person)->get()
            ->filter(fn (Automation $automation): bool => $this->access->mayReadDetails($automation, $person) && ($automation->created_by_user_id === $person->id || in_array($person->id, $automation->tell_user_ids, true)))
            ->values();
    }

    /**
     * @return array{needsYou: list<array{automation: string, text: string, url: string}>, happened: list<array{automation: string, text: string, url: string}>, quiet: array<string, int>, dropped: array<string, int>}
     */
    public function build(User $person, CarbonInterface $since): array
    {
        /** @var array<int, Automation> $automations */
        $automations = $this->automationsFor($person)->keyBy('id')->all();
        $ids = array_keys($automations);
        $openable = Repository::query()->selectable()->where('is_active', true)->pluck('slug')->all();
        $canOpen = fn (?string $repository): bool => $repository === null || (in_array($repository, $openable, true) && $this->access->mayOpenRepository($person, $repository));
        $link = fn (Automation $automation): string => $this->openUrl($automation, null);
        $needsYou = [];
        $happened = [];

        $runs = AutomationRun::query()->with('thread')->whereIn('automation_id', $ids)->where('created_at', '>=', $since->copy()->subDays(8))->get()->filter(fn (AutomationRun $run): bool => $canOpen($run->repository));
        $runUrl = fn (AutomationRun $run): string => $run->thread !== null && $this->threads->canSee($person, $run->thread) ? $this->openUrl($automations[$run->automation_id], $run->thread) : $link($automations[$run->automation_id]);
        // A headline is written in the run's thread, so a person who may not open that thread reads only that it happened.
        $headline = fn (AutomationRun $run, string $hidden): string => $run->thread === null || $this->threads->canSee($person, $run->thread) ? (string) $run->headline : $hidden;

        foreach ($runs->filter(fn (AutomationRun $run): bool => $run->asked_at !== null && $run->state === AutomationRunState::Running) as $run) {
            $needsYou[] = ['automation' => $automations[$run->automation_id]->name, 'text' => 'Waiting for your answer.', 'url' => $runUrl($run)];
        }

        foreach (AutomationDraft::query()->with('run.thread')->whereIn('automation_id', $ids)->where('state', AutomationDraftState::Waiting)->get()->filter(fn (AutomationDraft $draft): bool => $this->access->mayOpenRepository($person, $draft->run?->repository)) as $draft) {
            $title = BoardRunsData::mayRead($draft->run, $person) ? $draft->title : BoardRunsData::HIDDEN_DRAFT;
            $needsYou[] = ['automation' => $automations[$draft->automation_id]->name, 'text' => "Draft waiting: {$title}", 'url' => $link($automations[$draft->automation_id])];
        }

        foreach (AutomationSuggestion::query()->with('run.thread')->whereIn('automation_id', $ids)->where('state', AutomationSuggestionState::Open)->get()->filter(fn (AutomationSuggestion $suggestion): bool => $this->access->mayOpenRepository($person, $suggestion->run?->repository)) as $suggestion) {
            $why = BoardRunsData::mayRead($suggestion->run, $person) ? ": {$suggestion->why}" : ', from a private thread you cannot open.';
            $needsYou[] = ['automation' => $automations[$suggestion->automation_id]->name, 'text' => "Suggests a change to {$this->settingLabel($suggestion->setting)}{$why}", 'url' => $link($automations[$suggestion->automation_id])];
        }

        foreach (array_filter($automations, fn (Automation $automation): bool => ! $automation->is_active && filled($automation->paused_reason)) as $automation) {
            $needsYou[] = ['automation' => $automation->name, 'text' => "Paused. {$automation->paused_reason}", 'url' => $link($automation)];
        }

        $recent = $runs->filter(fn (AutomationRun $run): bool => $run->created_at !== null && $run->created_at->gte($since));

        foreach ($recent->filter(fn (AutomationRun $run): bool => $run->state === AutomationRunState::Failed) as $run) {
            $needsYou[] = ['automation' => $automations[$run->automation_id]->name, 'text' => 'A run failed. ' . $headline($run, ''), 'url' => $runUrl($run)];
        }

        foreach ($recent->filter(fn (AutomationRun $run): bool => $run->state === AutomationRunState::Result) as $run) {
            $happened[] = ['automation' => $automations[$run->automation_id]->name, 'text' => $headline($run, 'It found something, in a thread you cannot open.'), 'url' => $runUrl($run)];
        }

        $effects = AutomationEffect::query()->with('run')->whereIn('automation_id', $ids)->where('created_at', '>=', $since)->whereNotIn('kind', self::QUIET_EFFECTS)->get()
            ->filter(fn (AutomationEffect $effect): bool => $canOpen($effect->run?->repository))
            ->groupBy(fn (AutomationEffect $effect): string => $effect->automation_id . '|' . $effect->kind->value);

        foreach ($effects as $group) {
            /** @var AutomationEffect $first */
            $first = $group->first();
            $happened[] = ['automation' => $automations[$first->automation_id]->name, 'text' => $first->kind->label() . ($group->count() > 1 ? " ({$group->count()} times)" : ''), 'url' => $link($automations[$first->automation_id])];
        }

        return [
            'needsYou' => $needsYou,
            'happened' => $happened,
            'quiet' => $this->countsByName($recent->filter(fn (AutomationRun $run): bool => $run->state === AutomationRunState::Quiet), $automations),
            'dropped' => $this->droppedByName($automations, $since),
        ];
    }

    /** The names the board gives the settings a run may suggest a change to. */
    private const array SETTING_LABELS = [
        'runs_per_day' => 'runs per day', 'daily_limit' => 'runs per day', 'threads_per_run' => 'threads per run', 'open_at_once' => 'threads open at once',
        'same_work_days' => 'same work again after', 'failure_pause' => 'pause after failures', 'attention_days' => 'pause when unseen',
        'merge_rate_closed' => 'pause when unmerged', 'merge_rate_window' => 'pause when unmerged', 'event_batch' => 'event runs',
        'start_mode' => 'starting threads', 'repositories' => 'repositories', 'allowed_writes' => 'what it may change', 'schedule' => 'schedule',
    ];

    private function settingLabel(string $setting): string
    {
        return self::SETTING_LABELS[$setting] ?? str_replace(['_', '.'], ' ', $setting);
    }

    /**
     * @param  array{needsYou: list<array{automation: string, text: string, url: string}>, happened: list<array{automation: string, text: string, url: string}>, quiet: array<string, int>, dropped: array<string, int>}  $digest
     */
    public function isEmpty(array $digest): bool
    {
        return $digest['needsYou'] === [] && $digest['happened'] === [] && $digest['quiet'] === [] && $digest['dropped'] === [];
    }

    /**
     * @param  array{needsYou: list<array{automation: string, text: string, url: string}>, happened: list<array{automation: string, text: string, url: string}>, quiet: array<string, int>, dropped: array<string, int>}  $digest
     */
    public function summary(array $digest): string
    {
        $needs = count($digest['needsYou']);

        return 'Your automations: ' . ($needs === 0 ? 'nothing needs you' : "{$needs} " . ($needs === 1 ? 'thing needs' : 'things need') . ' you') . ', ' . count($digest['happened']) . ' happened.';
    }

    /**
     * @param  array{needsYou: list<array{automation: string, text: string, url: string}>, happened: list<array{automation: string, text: string, url: string}>, quiet: array<string, int>, dropped: array<string, int>}  $digest
     */
    public function markdown(array $digest): string
    {
        $lines = [$this->summary($digest)];

        foreach (['Needs you' => $digest['needsYou'], 'What happened' => $digest['happened']] as $heading => $items) {
            if ($items !== []) {
                array_push($lines, '', "## {$heading}", ...array_map(fn (array $item): string => "- [{$item['automation']}]({$item['url']}): {$item['text']}", $items));
            }
        }

        if ($digest['quiet'] !== []) {
            array_push($lines, '', '## Quiet runs', ...array_map(fn (string $name, int $count): string => "- {$name}: {$count} " . ($count === 1 ? 'run' : 'runs') . ' with nothing to report', array_keys($digest['quiet']), $digest['quiet']));
        }

        if ($digest['dropped'] !== []) {
            array_push($lines, '', '## Dropped events', ...array_map(fn (string $name, int $count): string => "- {$name}: {$count} " . ($count === 1 ? 'event was' : 'events were') . ' dropped', array_keys($digest['dropped']), $digest['dropped']));
        }

        return implode("\n", $lines);
    }

    /**
     * A link that is good for a week and says what it opens. The person is counted as having looked at the automation
     * only when they land on the target logged in, see AutomationDigestLinkController.
     */
    public function openUrl(?Automation $automation, ?Thread $thread): string
    {
        return URL::temporarySignedRoute('automations.digest.open', now()->addDays(self::LINK_DAYS), array_filter(['automation' => $automation?->id, 'thread' => $thread?->public_id]));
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
     * @param  iterable<AutomationRun|AutomationEvent>  $rows
     * @param  array<int, Automation>  $automations
     * @return array<string, int>
     */
    private function countsByName(iterable $rows, array $automations): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $name = $automations[$row->automation_id]->name;
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }

        return $counts;
    }
}
