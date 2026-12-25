<?php

namespace App\Services\Automations;

use App\Channels\Sentry\SentryPolicy;
use App\Enums\AutomationTrigger;
use App\Enums\BuiltInAutomation;
use App\Enums\RepositoryMode;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationVersion;
use App\Models\Repository;
use App\Models\User;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves changes to the card of an automation and keeps its versions. A save makes a version only when the card changed.
 * The person who turned the automation on agreed to one version of it: somebody else who changes what it does, or
 * loosens a limit, switches it off until a person turns it on again. Tightening never does.
 */
class AutomationVersions
{
    /**
     * Every field of the card, in the order the page shows them.
     *
     * @var list<string>
     */
    public const array CARD_COLUMNS = [
        'name', 'prompt', 'trigger', 'schedule', 'timezone', 'check', 'event_trigger', 'repository', 'repository_mode', 'repositories', 'repository_notes',
        'guardrails', 'start_mode', 'outcomes', 'steps', 'tell_user_ids', 'allowed_writes', 'claude_account_id', 'model', 'effort', 'daily_limit', 'is_private',
    ];

    /**
     * What a person agrees to when turning on, next to {@see Automation::CONSENT_COLUMNS}: the limits that can loosen.
     *
     * @var list<string>
     */
    public const array LOOSENING_COLUMNS = ['allowed_writes', 'repository_mode', 'repositories', 'steps', 'outcomes', 'start_mode', 'guardrails', 'daily_limit', 'event_trigger'];

    /** Fields whose order means nothing. */
    private const array SETS = ['repositories', 'tell_user_ids', 'allowed_writes'];

    /** The higher a number of these, the looser. The days of "same work again" are the other way round. */
    private const array HIGHER_IS_LOOSER = ['runs_per_day', 'threads_per_run', 'open_at_once', 'merge_rate_closed', 'failure_pause', 'attention_days'];

    private const array LEVELS = ['never' => 0, 'draft' => 1, 'by_itself' => 2];

    private const array BATCHES = ['day' => 0, 'hour' => 1, 'each' => 2];

    private const array MODES = ['one' => 0, 'list' => 1, 'all' => 2];

    public function __construct(private readonly Guardrails $guardrails) {}

    /**
     * The card that a person edits leaves out the repositories they cannot open, and sends its notes and limits back as a
     * whole. What the card has for those repositories stays as it is.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function withHiddenRepositories(Automation $automation, array $changes, User $actor): array
    {
        // One that Yak no longer has is hidden from everybody, so it goes with the next change.
        $hidden = fn (mixed $stored): array => array_filter(
            is_array($stored) ? $stored : [],
            fn (int|string $slug): bool => ! app(AutomationAccess::class)->mayOpenRepository($actor, (string) $slug)
                && Repository::query()->withoutVisibilityScope()->where('slug', (string) $slug)->exists(),
            ARRAY_FILTER_USE_KEY,
        );

        if (is_array($changes['repositories'] ?? null) && $automation->repository_mode === RepositoryMode::List && in_array($changes['repository_mode'] ?? RepositoryMode::List, [RepositoryMode::List, RepositoryMode::List->value], true)) {
            $changes['repositories'] = array_values(array_unique([...$changes['repositories'], ...array_keys($hidden(array_flip($automation->repositories ?? [])))]));
        }

        if (is_array($changes['repository_notes'] ?? null)) {
            $changes['repository_notes'] = [...$changes['repository_notes'], ...$hidden($automation->repository_notes)];
        }

        if (is_array($changes['guardrails'] ?? null)) {
            $limits = [...(array) ($changes['guardrails'][Guardrails::REPOSITORIES] ?? []), ...$hidden($automation->guardrails[Guardrails::REPOSITORIES] ?? null)];
            $changes['guardrails'] = [...$changes['guardrails'], ...($limits === [] ? [] : [Guardrails::REPOSITORIES => $limits])];
        }

        return $changes;
    }

    /**
     * Applies the changes to the card and makes a version when the card changed. Under a lock, so a change never lands
     * on an automation that another person turned on a moment ago.
     *
     * @param  array<string, mixed>  $changes  card columns and their new values
     * @param  AutomationRun|null  $sourceRun  the run whose suggestion this is
     */
    public function save(Automation $automation, array $changes, User $actor, ?string $note = null, ?AutomationRun $sourceRun = null): Automation
    {
        return DB::transaction(function () use ($automation, $changes, $actor, $note, $sourceRun): Automation {
            $locked = Automation::query()->lockForUpdate()->findOrFail($automation->id);
            $before = $this->baseline($locked, $actor);
            $locked->fill($this->clean($this->withHiddenRepositories($locked, $changes, $actor)));
            // A person changing the card is looking after it.
            $locked->forceFill(['last_attended_at' => now()]);
            $switch = app(AutomationSwitch::class);
            $switch->settleWhoItIsFor($locked, $actor);

            // An address that was made for the Call trigger stops working when the trigger goes, and does not come back with it.
            if ($locked->trigger !== AutomationTrigger::Call) {
                $locked->call_token_hash = null;
            }

            $consented = AutomationVersion::query()->find($locked->consented_version_id);
            $consentedCard = $consented === null ? $before : $consented->card;

            // A built-in acts for the team, not for one person, so nobody else has to agree to a change of it.
            if ($locked->is_active && $locked->built_in === null && $locked->created_by_user_id !== $actor->id && $this->needsConsent($consentedCard, $this->card($locked))) {
                $locked->forceFill(['is_active' => false, 'next_run_at' => null]);
            }

            if ($locked->is_active) {
                $switch->assertReady($locked, $locked->createdBy ?? $actor);

                // Yak's own triggers start a built-in, never the clock of this runner, which refuses built-ins.
                if ($locked->trigger === AutomationTrigger::Time) {
                    $locked->next_run_at = $locked->built_in !== null ? null : app(AutomationSchedule::class)->next($locked, CarbonImmutable::now());
                }

                // A check runs from its own clock, which starts at once, as when it is turned on or switched from a schedule.
                if ($locked->trigger === AutomationTrigger::Check && ($locked->next_run_at === null || $locked->isDirty('trigger'))) {
                    $locked->next_run_at = now();
                }
            }

            // The runs per day on the Sentry job's board is the team's Sentry daily limit, which its settings show too.
            if ($locked->built_in === BuiltInAutomation::SentryIssues->value && $locked->isDirty('daily_limit')) {
                SentryPolicy::saveGlobal([...SentryPolicy::global()->values, 'dailyLimit' => $locked->daily_limit]);
            }

            // So is the runs per day of one repository on the board and that repository's own Sentry limit.
            if ($locked->built_in === BuiltInAutomation::SentryIssues->value && $locked->isDirty('guardrails')) {
                $locked->guardrails = $this->syncSentryRepositoryLimits((array) ($locked->getOriginal('guardrails') ?? []), (array) ($locked->guardrails ?? []));
            }

            $locked->save();
            $version = $this->snapshot($locked, $actor, $note, $sourceRun);

            // The person it acts for changing it is the person agreeing to it.
            if ($version !== null && $locked->is_active && $locked->created_by_user_id === $actor->id) {
                $locked->forceFill(['consented_version_id' => $version->id])->save();
            }

            $automation->setRawAttributes($locked->getAttributes(), true);

            return $automation;
        });
    }

    /**
     * Makes a version of the card as it is now, when it differs from the current one. Call it inside a transaction that locks the automation.
     */
    public function snapshot(Automation $automation, ?User $actor, ?string $note = null, ?AutomationRun $sourceRun = null, ?int $parentNumber = null): ?AutomationVersion
    {
        $card = $this->card($automation);
        $hash = $this->hash($card);
        $current = $automation->current_version_id === null ? null : AutomationVersion::query()->find($automation->current_version_id);

        if ($current?->card_hash === $hash) {
            return null;
        }

        $version = AutomationVersion::query()->create([
            'automation_id' => $automation->id,
            'number' => (int) AutomationVersion::query()->where('automation_id', $automation->id)->max('number') + 1,
            'card' => $card,
            'card_hash' => $hash,
            'consent_hash' => $this->consentHash($card),
            'created_by_user_id' => $actor?->id,
            'note' => $note,
            'source_run_id' => $sourceRun?->id,
            'parent_number' => $parentNumber ?? $current?->number,
        ]);
        $automation->forceFill(['current_version_id' => $version->id])->save();

        return $version;
    }

    /**
     * Puts the card of an earlier version back. The result is a new version, so nothing in the list is lost.
     *
     * @throws ValidationException when the card could not run as it is now
     */
    public function restore(Automation $automation, AutomationVersion $version, User $actor): Automation
    {
        $card = $version->card;

        // Only an admin picks all repositories, also by bringing back a version that had them.
        if (($card['repository_mode'] ?? null) === RepositoryMode::All->value && $automation->repository_mode !== RepositoryMode::All && ! $actor->isAdmin()) {
            throw ValidationException::withMessages(['repository_mode' => 'Only an admin can pick all repositories. This version runs in all of them.']);
        }

        // A card keeps an empty list as null so that equal cards hash alike; the automation keeps it as a list.
        foreach (self::SETS as $column) {
            $card[$column] ??= [];
        }

        return $this->save($automation, $card, $actor, 'Restored version ' . $version->number);
    }

    /**
     * What changed between two versions of a card: the prompt as lines, and the other settings in plain words.
     *
     * @return array{prompt: list<array{type: 'same'|'add'|'remove', text: string}>, changes: list<string>}
     */
    public function diff(AutomationVersion $from, AutomationVersion $to): array
    {
        $changes = [];

        foreach (self::CARD_COLUMNS as $column) {
            $old = $from->card[$column] ?? null;
            $new = $to->card[$column] ?? null;

            if ($column !== 'prompt' && $old !== $new) {
                array_push($changes, ...$this->describe($column, $old, $new));
            }
        }

        return ['prompt' => $this->lines((string) ($from->card['prompt'] ?? ''), (string) ($to->card['prompt'] ?? '')), 'changes' => $changes];
    }

    /**
     * @return list<string>
     */
    private function describe(string $column, mixed $old, mixed $new): array
    {
        $label = ucfirst(str_replace('_', ' ', $column));
        $show = fn (mixed $value): string => match (true) {
            $value === null || $value === [] => 'nothing',
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value),
        };

        if (in_array($column, ['guardrails', 'outcomes'], true)) {
            $lines = [];

            foreach (array_unique([...array_keys((array) $old), ...array_keys((array) $new)]) as $key) {
                $before = ((array) $old)[$key] ?? null;
                $after = ((array) $new)[$key] ?? null;
                $before === $after || $lines[] = ucfirst(str_replace('_', ' ', (string) $key)) . ($column === 'outcomes' ? ' outcome' : '') . ': ' . ($before === null ? 'team default' : $show($before)) . ' to ' . ($after === null ? 'team default' : $show($after));
            }

            return $lines;
        }

        if ($column === 'steps') {
            $before = array_map(fn (mixed $step): string => (string) ($step['step'] ?? ''), (array) $old);
            $after = array_map(fn (mixed $step): string => (string) ($step['step'] ?? ''), (array) $new);

            return $before === $after && $old !== $new ? ['Step settings changed'] : $this->listChange('Steps', $before, $after);
        }

        if (in_array($column, ['repositories', 'allowed_writes', 'tell_user_ids'], true)) {
            return $this->listChange($label, (array) $old, (array) $new);
        }

        return [$label . ': ' . $show($old) . ' to ' . $show($new)];
    }

    /**
     * @param  array<int|string, mixed>  $old
     * @param  array<int|string, mixed>  $new
     * @return list<string>
     */
    private function listChange(string $label, array $old, array $new): array
    {
        $added = array_values(array_diff($new, $old));
        $removed = array_values(array_diff($old, $new));

        return array_values(array_filter([
            $added === [] ? null : $label . ' added: ' . implode(', ', $added),
            $removed === [] ? null : $label . ' removed: ' . implode(', ', $removed),
            $added === [] && $removed === [] ? $label . ' reordered' : null,
        ]));
    }

    /**
     * A line diff by the longest common run of lines.
     *
     * @return list<array{type: 'same'|'add'|'remove', text: string}>
     */
    private function lines(string $old, string $new): array
    {
        $a = $old === '' ? [] : explode("\n", $old);
        $b = $new === '' ? [] : explode("\n", $new);
        $common = array_fill(0, count($a) + 1, array_fill(0, count($b) + 1, 0));

        for ($i = count($a) - 1; $i >= 0; $i--) {
            for ($j = count($b) - 1; $j >= 0; $j--) {
                $common[$i][$j] = $a[$i] === $b[$j] ? $common[$i + 1][$j + 1] + 1 : max($common[$i + 1][$j], $common[$i][$j + 1]);
            }
        }

        $lines = [];
        [$i, $j] = [0, 0];

        while ($i < count($a) || $j < count($b)) {
            if ($i < count($a) && $j < count($b) && $a[$i] === $b[$j]) {
                $lines[] = ['type' => 'same', 'text' => $a[$i++]];
                $j++;
            } elseif ($j < count($b) && ($i === count($a) || $common[$i][$j + 1] >= $common[$i + 1][$j])) {
                $lines[] = ['type' => 'add', 'text' => $b[$j++]];
            } else {
                $lines[] = ['type' => 'remove', 'text' => $a[$i++]];
            }
        }

        return $lines;
    }

    /**
     * Moves every version of the automation to a repository's new name, so a version agreed to before the rename still
     * matches the card after it and nobody's next save reads the rename as more access.
     */
    public function renameRepository(Automation $automation, string $oldSlug, string $newSlug): void
    {
        $swap = fn (mixed $slug): mixed => $slug === $oldSlug ? $newSlug : $slug;
        $swapKeys = fn (mixed $keyed): mixed => is_array($keyed) && ! array_is_list($keyed) ? array_combine(array_map($swap, array_keys($keyed)), array_values($keyed)) : $keyed;

        foreach ($automation->versions()->get() as $version) {
            $card = $version->card;
            $card['repository'] = $swap($card['repository'] ?? null);
            $card['repositories'] = $this->canonical(array_map($swap, (array) ($card['repositories'] ?? [])), true);
            $card['repository_notes'] = $swapKeys($card['repository_notes'] ?? null);

            if (is_array($card['guardrails'] ?? null) && isset($card['guardrails'][Guardrails::REPOSITORIES])) {
                $card['guardrails'][Guardrails::REPOSITORIES] = $swapKeys($card['guardrails'][Guardrails::REPOSITORIES]);
            }

            if ($card !== $version->card) {
                $version->forceFill(['card' => $card, 'card_hash' => $this->hash($card), 'consent_hash' => $this->consentHash($card)])->save();
            }
        }
    }

    /**
     * What the person looked at, as one short key.
     */
    public function cardHash(Automation $automation): string
    {
        return $this->hash($this->card($automation));
    }

    /**
     * The card as it is stored in a version: every field, in one form whatever order or type it came in.
     *
     * @return array<string, mixed>
     */
    public function card(Automation $automation): array
    {
        $card = [];

        foreach (self::CARD_COLUMNS as $column) {
            $value = $automation->getAttribute($column);
            $card[$column] = $this->canonical($value instanceof BackedEnum ? $value->value : $value, in_array($column, self::SETS, true));
        }

        $card['daily_limit'] = (int) $automation->daily_limit;
        $card['is_private'] = (bool) $automation->is_private;

        return $card;
    }

    /**
     * Whether a change from one card to another needs the consent of the person it acts for.
     *
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     */
    public function needsConsent(array $from, array $to): bool
    {
        if ($this->consentHash($from) === $this->consentHash($to)) {
            return false;
        }

        foreach (Automation::CONSENT_COLUMNS as $column) {
            if (($from[$column] ?? null) !== ($to[$column] ?? null)) {
                return true;
            }
        }

        return $this->isLoosened($from, $to);
    }

    /**
     * Whether the second card lets the automation do more than the first: more repositories, steps, outcome levels or
     * writes, a higher limit, or starting threads by itself.
     *
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     */
    public function isLoosened(array $from, array $to): bool
    {
        $rank = fn (array $ranks, mixed $value): int => is_string($value) ? ($ranks[$value] ?? 0) : 0;

        if ($rank(self::MODES, $to['repository_mode'] ?? null) > $rank(self::MODES, $from['repository_mode'] ?? null)
            || $rank(self::LEVELS, $to['start_mode'] ?? null) > $rank(self::LEVELS, $from['start_mode'] ?? null)
            || (int) ($to['daily_limit'] ?? 0) > (int) ($from['daily_limit'] ?? 0)
            // A card that ran in all repositories already covered any it now lists.
            || (($from['repository_mode'] ?? null) !== RepositoryMode::All->value && $this->gained($from['repositories'] ?? null, $to['repositories'] ?? null) !== [])
            || $this->gained($from['allowed_writes'] ?? null, $to['allowed_writes'] ?? null) !== []
            || $this->gained($this->stepNames($from), $this->stepNames($to)) !== []
            || $this->gained($from['event_trigger']['kinds'] ?? null, $to['event_trigger']['kinds'] ?? null) !== []
            || $rank(self::BATCHES, $this->batchOf($to)) > $rank(self::BATCHES, $this->batchOf($from))) {
            return true;
        }

        // A kind without its own level falls back to draft, and threads to the start mode, so removing a stricter level loosens it.
        $fromOutcomes = (array) ($from['outcomes'] ?? []);
        $toOutcomes = (array) ($to['outcomes'] ?? []);
        $fallback = fn (array $card, string $kind): mixed => $kind === 'threads' ? ($card['start_mode'] ?? 'draft') : 'draft';

        foreach (array_keys([...$fromOutcomes, ...$toOutcomes]) as $kind) {
            if ($rank(self::LEVELS, $toOutcomes[$kind] ?? $fallback($to, $kind)) > $rank(self::LEVELS, $fromOutcomes[$kind] ?? $fallback($from, $kind))) {
                return true;
            }
        }

        // Step settings and event filters can widen what a run sees in ways a rank can't tell, so any change counts.
        if ($this->hash((array) ($from['steps'] ?? [])) !== $this->hash((array) ($to['steps'] ?? []))
            || $this->hash((array) ($from['event_trigger']['filters'] ?? [])) !== $this->hash((array) ($to['event_trigger']['filters'] ?? []))) {
            return true;
        }

        return $this->guardrailsLoosened((array) ($from['guardrails'] ?? []), (array) ($to['guardrails'] ?? []), $from['daily_limit'] ?? null, $to['daily_limit'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $from  overrides of the old card
     * @param  array<string, mixed>  $to  overrides of the new card
     * @param  mixed  $fromDailyLimit  the old card's runs a day, which a repository without its own limit runs under
     * @param  mixed  $toDailyLimit  the new card's runs a day
     */
    private function guardrailsLoosened(array $from, array $to, mixed $fromDailyLimit = null, mixed $toDailyLimit = null): bool
    {
        $defaults = $this->guardrails->defaults();
        $old = [...$defaults, ...$this->guardrails->clamp($from)];
        $new = [...$defaults, ...$this->guardrails->clamp($to)];

        foreach (self::HIGHER_IS_LOOSER as $key) {
            if ((int) $new[$key] > (int) $old[$key]) {
                return true;
            }
        }

        // Fewer pull requests in the merge-rate window make the pause harder to reach, and a window below the closed count turns it off.
        if ((int) $new['merge_rate_window'] < (int) $old['merge_rate_window']
            || (int) $new['same_work_days'] < (int) $old['same_work_days']
            || (self::BATCHES[$new['event_batch']] ?? 0) > (self::BATCHES[$old['event_batch']] ?? 0)) {
            return true;
        }

        // A repository's own limit wins over the automation's, so compare what each repository ends up with.
        $oldRepositories = (array) ($old[Guardrails::REPOSITORIES] ?? []);
        $newRepositories = (array) ($new[Guardrails::REPOSITORIES] ?? []);

        // A run reads a repository's runs_per_day in place of the card's daily_limit, so that is what it falls back to.
        $fallbacks = [
            'runs_per_day' => [$fromDailyLimit ?? $old['runs_per_day'], $toDailyLimit ?? $new['runs_per_day']],
            'open_at_once' => [$old['open_at_once'], $new['open_at_once']],
        ];

        foreach (array_keys([...$oldRepositories, ...$newRepositories]) as $slug) {
            foreach ($fallbacks as $key => [$oldFallback, $newFallback]) {
                $before = (int) (((array) ($oldRepositories[$slug] ?? []))[$key] ?? $oldFallback);
                $after = (int) (((array) ($newRepositories[$slug] ?? []))[$key] ?? $newFallback);

                if ($after > $before) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $card
     */
    public function consentHash(array $card): string
    {
        return $this->hash(array_intersect_key($card, array_flip([...Automation::CONSENT_COLUMNS, ...self::LOOSENING_COLUMNS])));
    }

    /**
     * A version for what the automation is before this change, so the first change of an older automation has something to compare with.
     *
     * @return array<string, mixed>
     */
    private function baseline(Automation $automation, User $actor): array
    {
        $card = $this->card($automation);

        if ($automation->current_version_id === null) {
            $version = $this->snapshot($automation, $actor);

            if ($version !== null && $automation->is_active && $automation->consented_version_id === null) {
                $automation->forceFill(['consented_version_id' => $version->id])->save();
            }
        }

        return $card;
    }

    /**
     * Keeps the guardrails to the keys that exist and the values within the ceilings.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function clean(array $changes): array
    {
        $changes = array_intersect_key($changes, array_flip(self::CARD_COLUMNS));

        if (array_key_exists('guardrails', $changes)) {
            $changes['guardrails'] = is_array($changes['guardrails']) && $changes['guardrails'] !== [] ? $this->guardrails->clamp($changes['guardrails']) : null;
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $card
     * @return list<string>
     */
    private function stepNames(array $card): array
    {
        return array_values(array_map(fn (mixed $step): string => (string) ($step['step'] ?? ''), (array) ($card['steps'] ?? [])));
    }

    /**
     * @return list<mixed>
     */
    private function gained(mixed $from, mixed $to): array
    {
        return array_values(array_diff((array) $to, (array) $from));
    }

    /**
     * Empty is null, maps are in key order, and a set is in value order, so the same card is always the same text.
     */
    private function canonical(mixed $value, bool $isSet = false): mixed
    {
        if (is_string($value)) {
            return trim($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        if ($value === []) {
            return null;
        }

        if (array_is_list($value)) {
            $value = array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
            $isSet && sort($value);

            return $value;
        }

        ksort($value);

        return array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
    }

    /**
     * @param  array<string, mixed>  $card
     */
    private function hash(array $card): string
    {
        return sha1((string) json_encode($card));
    }

    /**
     * @param  array<string, mixed>  $from
     * @param  array<string, mixed>  $to
     * @return array<string, mixed> the new guardrails, with a limit above the ceiling kept when the board saved it unchanged
     */
    private function syncSentryRepositoryLimits(array $from, array $to): array
    {
        $before = (array) ($from[Guardrails::REPOSITORIES] ?? []);
        $after = (array) ($to[Guardrails::REPOSITORIES] ?? []);

        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $slug) {
            $limit = $after[$slug]['runs_per_day'] ?? null;
            $old = $before[$slug]['runs_per_day'] ?? null;
            // The board shows a Sentry limit above its ceiling as the ceiling; saving that shown value again keeps the limit.
            $shown = is_numeric($old) ? min((int) $old, $this->guardrails->ceilings()['runs_per_day'] ?? PHP_INT_MAX) : null;

            if (is_numeric($limit) && $old !== $limit && (int) $limit === $shown) {
                $to[Guardrails::REPOSITORIES][$slug]['runs_per_day'] = $old;

                continue;
            }

            $repository = Repository::query()->where('slug', $slug)->first();

            if ($repository === null || $old === $limit) {
                continue;
            }

            $policy = $repository->sentry_policy ?? [];
            $policy['dailyLimit'] = is_numeric($limit) ? (int) $limit : null;
            $repository->forceFill(['sentry_policy' => SentryPolicy::overrides($policy)])->saveQuietly();
        }

        return $to;
    }

    /**
     * The batch the drain uses for a card: the When box, else the card's guardrail, else the team default.
     *
     * @param  array<string, mixed>  $card
     */
    private function batchOf(array $card): mixed
    {
        return $card['event_trigger']['batch'] ?? $card['guardrails']['event_batch'] ?? $this->guardrails->defaults()['event_batch'] ?? null;
    }
}
