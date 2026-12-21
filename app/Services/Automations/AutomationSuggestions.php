<?php

namespace App\Services\Automations;

use App\Enums\AutomationEffectKind;
use App\Enums\AutomationEventKind;
use App\Enums\AutomationSuggestionState;
use App\Enums\RepositoryMode;
use App\Enums\StartMode;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\AutomationRun;
use App\Models\AutomationSuggestion;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Connections\ConnectionAccess;
use Illuminate\Support\Facades\DB;

/**
 * What a run may suggest to its own card, and what accepting or dismissing a suggestion does. A suggestion changes
 * nothing until a person accepts it, and accepting never grants access: a repository or connection must already be theirs to use.
 */
class AutomationSuggestions
{
    /** A dismissed suggestion for a setting does not come back for this long. */
    public const int COOLDOWN_DAYS = 30;

    private const int MEMORY_LIMIT = 8000;

    private const array SCHEDULE_EVERY = ['hour', 'day', 'weekday', 'week', 'month'];

    public function __construct(
        private readonly Guardrails $guardrails,
        private readonly AutomationVersions $versions,
        private readonly ConnectionAccess $connectionAccess,
    ) {}

    /**
     * @return list<string> every setting a run may suggest
     */
    public function settings(): array
    {
        return [...array_keys(Guardrails::DEFAULTS), 'start_mode', 'repositories', 'allowed_writes', 'schedule', 'event_trigger'];
    }

    /**
     * The value of the setting on the card now.
     */
    public function current(Automation $automation, string $setting): mixed
    {
        return match (true) {
            $this->isDailyLimit($automation, $setting) => $automation->daily_limit,
            $this->isCardBatch($automation, $setting) => $automation->event_trigger['batch'] ?? $this->guardrails->for($automation)['event_batch'],
            array_key_exists($setting, Guardrails::DEFAULTS) => $this->guardrails->for($automation)[$setting] ?? Guardrails::DEFAULTS[$setting],
            $setting === 'start_mode' => $automation->start_mode->value,
            $setting === 'repositories' => $automation->repositories ?? [],
            default => $automation->getAttribute($setting),
        };
    }

    /**
     * Checks the value a run suggests and returns it in the form the card keeps it, or the sentence that tells the run what is wrong.
     *
     * @return array{value: mixed, refusal: null}|array{value: null, refusal: string}
     */
    public function normalize(string $setting, mixed $value): array
    {
        $refusal = fn (string $sentence): array => ['value' => null, 'refusal' => $sentence];
        $accepted = fn (mixed $normalized): array => ['value' => $normalized, 'refusal' => null];

        if (array_key_exists($setting, Guardrails::DEFAULTS)) {
            if ($setting === 'event_batch') {
                return in_array($value, Guardrails::EVENT_BATCHES, true) ? $accepted($value) : $refusal('event_batch is one of: ' . implode(', ', Guardrails::EVENT_BATCHES) . '.');
            }

            $maximum = Guardrails::CEILINGS[$setting] ?? PHP_INT_MAX;

            if (! is_int($value) || $value < 1) {
                return $refusal("{$setting} is a whole number of 1 or more.");
            }

            return $value > $maximum ? $refusal("{$setting} cannot go above {$maximum}, which is the most Yak allows.") : $accepted($value);
        }

        return match ($setting) {
            'start_mode' => is_string($value) && StartMode::tryFrom($value) !== null ? $accepted($value) : $refusal('start_mode is one of: by_itself, draft, never.'),
            'repositories' => $this->repositories($value),
            'allowed_writes' => $this->writes($value),
            // The agent writes a schedule as propose_automation takes it, so it is stored in the shape a person's schedule has.
            'schedule' => is_array($value) && in_array($value['every'] ?? null, self::SCHEDULE_EVERY, true) ? $accepted(AutomationSchedule::normalize([
                ...$value,
                'daysOfWeek' => $value['daysOfWeek'] ?? $value['days_of_week'] ?? $value['day_of_week'] ?? null,
                'dayOfMonth' => $value['dayOfMonth'] ?? $value['day_of_month'] ?? null,
            ])) : $refusal('schedule is an object with `every` set to one of: ' . implode(', ', self::SCHEDULE_EVERY) . '.'),
            'event_trigger' => $this->eventTrigger($value),
            default => $refusal("{$setting} is not a setting you may suggest a change to. You may suggest: " . implode(', ', $this->settings()) . '.'),
        };
    }

    /**
     * The sentence that stops a new suggestion for the setting, or null: one is open already, or a person dismissed one lately.
     */
    public function blocked(Automation $automation, string $setting): ?string
    {
        if ($automation->suggestions()->where('setting', $setting)->where('state', AutomationSuggestionState::Open)->exists()) {
            return "A suggestion for {$setting} is open already. Do not make another one before a person answers it.";
        }

        $dismissed = $automation->suggestions()->where('setting', $setting)->where('state', AutomationSuggestionState::Dismissed)->where('decided_at', '>', now()->subDays(self::COOLDOWN_DAYS))->latest('decided_at')->first();

        if ($dismissed === null) {
            return null;
        }

        $reason = filled($dismissed->dismiss_reason) ? " Their reason: {$dismissed->dismiss_reason}" : '';

        return "A person dismissed a suggestion for {$setting} on {$dismissed->decided_at?->toDateString()}. Do not suggest it again before " . $dismissed->decided_at?->addDays(self::COOLDOWN_DAYS)->toDateString() . ".{$reason}";
    }

    /**
     * Why this person may not accept the suggestion, as `[status, sentence]`, or null.
     *
     * @return array{0: int, 1: string}|null
     */
    public function refusalToAccept(AutomationSuggestion $suggestion, User $by): ?array
    {
        $setting = $suggestion->setting;

        if ($this->isPastCeiling($suggestion) && ! $by->isAdmin()) {
            return [403, "Only an admin can accept this: it is above the team's limit for {$setting}."];
        }

        if (in_array($setting, ['repositories', 'allowed_writes'], true) && $suggestion->automation->created_by_user_id !== $by->id) {
            return [403, 'Only the person this automation acts for can allow this, because its runs act in their name.'];
        }

        if ($setting === 'repositories') {
            foreach ((array) $suggestion->to as $slug) {
                $repository = Repository::query()->selectable()->where('slug', $slug)->first();

                if ($repository === null || ! $repository->is_active) {
                    return [422, "{$slug} is not connected to Yak. An admin connects it first."];
                }
            }
        }

        if ($setting === 'allowed_writes') {
            foreach ((array) $suggestion->to as $name) {
                $connection = Connection::query()->where('slug', strtok((string) $name, '.'))->first();

                if ($connection === null) {
                    return [422, "The connection of {$name} does not exist. An admin adds it first, then the owner allows it."];
                }

                if (! $this->connectionAccess->mayUse($by, $connection)) {
                    return [403, "You do not have access to {$connection->name}, so you cannot allow its tools."];
                }
            }
        }

        return null;
    }

    /**
     * Records a suggestion of a run.
     */
    public function make(AutomationRun $run, string $setting, mixed $to, string $why, ?string $evidence): AutomationSuggestion
    {
        $automation = $run->automation;
        $suggestion = $automation->suggestions()->create([
            'automation_run_id' => $run->id,
            'setting' => $setting,
            'from' => $this->current($automation, $setting),
            'to' => $to,
            'why' => $why,
            'evidence' => $evidence,
            'state' => AutomationSuggestionState::Open,
        ]);

        app(AutomationLedger::class)->record($run, AutomationEffectKind::SuggestionMade, 'suggestion', $suggestion->public_id, ['setting' => $setting, 'why' => $why]);

        return $suggestion;
    }

    /**
     * Applies the suggestion as a change of the person who accepts: a new version of the card, labelled with the run.
     * Returns false when somebody answered it first.
     */
    public function accept(AutomationSuggestion $suggestion, User $by): bool
    {
        return DB::transaction(function () use ($suggestion, $by): bool {
            $locked = AutomationSuggestion::query()->lockForUpdate()->find($suggestion->id);

            if ($locked === null || $locked->state !== AutomationSuggestionState::Open) {
                return false;
            }

            $automation = Automation::query()->lockForUpdate()->findOrFail($locked->automation_id);

            if ($this->isPastCeiling($locked)) {
                $ceilings = [...$this->guardrails->ceilings(), $locked->setting => (int) $locked->to];
                $this->guardrails->saveTeam($this->guardrails->defaults(), $ceilings);
            }

            $this->versions->save($automation, $this->changes($automation, $locked), $by, "Accepted: {$locked->why}", $locked->run);

            $locked->forceFill(['state' => AutomationSuggestionState::Accepted, 'decided_by_user_id' => $by->id, 'decided_at' => now()])->save();
            $automation->forceFill(['last_attended_at' => now()])->save();

            return true;
        });
    }

    /**
     * Closes the suggestion and, when a person gave a reason, writes it into the memory of the repository of its run.
     */
    public function dismiss(AutomationSuggestion $suggestion, User $by, ?string $reason): bool
    {
        return DB::transaction(function () use ($suggestion, $by, $reason): bool {
            $locked = AutomationSuggestion::query()->lockForUpdate()->find($suggestion->id);

            if ($locked === null || $locked->state !== AutomationSuggestionState::Open) {
                return false;
            }

            $reason = filled($reason) ? trim((string) $reason) : null;
            $locked->forceFill(['state' => AutomationSuggestionState::Dismissed, 'decided_by_user_id' => $by->id, 'decided_at' => now(), 'dismiss_reason' => $reason])->save();
            $locked->automation->forceFill(['last_attended_at' => now()])->save();

            if ($reason !== null) {
                $this->rememberDismissal($locked, $by, $reason);
            }

            return true;
        });
    }

    /**
     * @return array<string, mixed> the card columns that the suggestion changes
     */
    private function changes(Automation $automation, AutomationSuggestion $suggestion): array
    {
        $setting = $suggestion->setting;

        if ($this->isDailyLimit($automation, $setting)) {
            return ['daily_limit' => (int) $suggestion->to];
        }

        if ($this->isCardBatch($automation, $setting)) {
            return ['event_trigger' => [...($automation->event_trigger ?? []), 'batch' => $suggestion->to]];
        }

        if (array_key_exists($setting, Guardrails::DEFAULTS)) {
            return ['guardrails' => [...($automation->guardrails ?? []), $setting => $suggestion->to]];
        }

        if ($setting === 'repositories') {
            $slugs = array_values((array) $suggestion->to);

            // A named list narrows a card that ran in all repositories, so the mode follows the list.
            return ['repositories' => $slugs, 'repository_mode' => match (true) {
                count($slugs) > 1 => RepositoryMode::List,
                $automation->repository_mode === RepositoryMode::All => RepositoryMode::One,
                default => $automation->repository_mode,
            }];
        }

        return [$setting => $suggestion->to];
    }

    /**
     * The runs a day of an automation a person made is its daily limit; only built-ins keep it among their guardrails.
     */
    private function isDailyLimit(Automation $automation, string $setting): bool
    {
        return $setting === 'runs_per_day' && $automation->built_in === null;
    }

    /**
     * The batch an event automation waits for is on its When box, which wins over the team default the drain falls back to.
     */
    private function isCardBatch(Automation $automation, string $setting): bool
    {
        return $setting === 'event_batch' && $automation->event_trigger !== null;
    }

    private function isPastCeiling(AutomationSuggestion $suggestion): bool
    {
        $ceiling = $this->guardrails->ceilings()[$suggestion->setting] ?? null;

        return $ceiling !== null && is_int($suggestion->to) && $suggestion->to > $ceiling;
    }

    private function rememberDismissal(AutomationSuggestion $suggestion, User $by, string $reason): void
    {
        $automation = $suggestion->automation;
        $repository = ($suggestion->automation_run_id === null ? null : AutomationRun::query()->whereKey($suggestion->automation_run_id)->value('repository')) ?? ($automation->repositories[0] ?? Repository::WORKSPACE_SLUG);
        $last = AutomationMemoryVersion::query()->where('automation_id', $automation->id)->where('repository', $repository)->orderByDesc('number')->first();

        $line = "\n\n{$by->name} dismissed the suggestion to change {$suggestion->setting} on " . now()->toDateString() . ". Their reason: {$reason}\n";
        $content = trim((string) $last?->content) . $line;

        // The memory is people's notes as much as the agent's, so a dismissal that does not fit is left out, never cut in.
        if (mb_strlen($content) > self::MEMORY_LIMIT) {
            return;
        }

        AutomationMemoryVersion::query()->create([
            'automation_id' => $automation->id,
            'repository' => $repository,
            'number' => ($last->number ?? 0) + 1,
            'content' => $content,
            'sha256' => hash('sha256', $content),
            'created_by_user_id' => $by->id,
            'note' => "Dismissed a suggestion for {$suggestion->setting}",
            'is_public' => app(AutomationMemory::class)->isPublicNote($repository, $last),
        ]);
    }

    /**
     * @return array{value: list<string>, refusal: null}|array{value: null, refusal: string}
     */
    private function repositories(mixed $value): array
    {
        if (! is_array($value) || $value === [] || count($value) > 50 || array_filter($value, fn (mixed $slug): bool => ! is_string($slug) || $slug === '') !== []) {
            return ['value' => null, 'refusal' => 'repositories is a list of repository slugs, at least one.'];
        }

        $slugs = array_values(array_unique($value));
        $known = Repository::query()->selectable()->where('is_active', true)->whereIn('slug', $slugs)->pluck('slug')->all();
        $missing = array_values(array_diff($slugs, $known));

        return $missing === []
            ? ['value' => $slugs, 'refusal' => null]
            : ['value' => null, 'refusal' => implode(', ', $missing) . ' is not connected to Yak. A suggestion never grants access: an admin connects the repository first.'];
    }

    /**
     * @return array{value: list<string>, refusal: null}|array{value: null, refusal: string}
     */
    private function writes(mixed $value): array
    {
        if (! is_array($value) || array_filter($value, fn (mixed $name): bool => ! is_string($name) || ! str_contains($name, '.')) !== []) {
            return ['value' => null, 'refusal' => 'allowed_writes is a list of tool names written as connection.tool, for example linear.save_issue.'];
        }

        foreach ($value as $name) {
            if (! Connection::query()->where('slug', strtok($name, '.'))->exists()) {
                return ['value' => null, 'refusal' => "There is no connection for {$name}. A new connection or MCP server is added by an admin first, then the owner allows its tools. Suggest it again after that."];
            }
        }

        return ['value' => array_values(array_unique($value)), 'refusal' => null];
    }

    /**
     * @return array{value: array<string, mixed>, refusal: null}|array{value: null, refusal: string}
     */
    private function eventTrigger(mixed $value): array
    {
        $kinds = is_array($value) ? ($value['kinds'] ?? null) : null;
        $valid = array_map(fn (AutomationEventKind $kind): string => $kind->value, AutomationEventKind::cases());

        if (! is_array($kinds) || $kinds === [] || array_diff($kinds, $valid) !== []) {
            return ['value' => null, 'refusal' => 'event_trigger is an object with `kinds`, a list of event kinds such as pull_request.merged, and optionally `batch` (each, hour or day).'];
        }

        if (isset($value['batch']) && ! in_array($value['batch'], Guardrails::EVENT_BATCHES, true)) {
            return ['value' => null, 'refusal' => 'The batch of an event trigger is one of: ' . implode(', ', Guardrails::EVENT_BATCHES) . '.'];
        }

        return ['value' => $value, 'refusal' => null];
    }
}
