<?php

namespace App\Services\Automations;

use App\Channels\ChannelRegistry;
use App\Channels\Sentry\SentryPolicy;
use App\Enums\BuiltInAutomation;
use App\Enums\RepositoryMode;
use App\Enums\StartMode;
use App\Models\Automation;
use App\Models\Repository;
use App\Models\Setting;
use App\Services\ObservationRecorder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The switch and the repositories of each job that Yak starts by itself. A job is on, in every repository, until an
 * admin says otherwise. Each job asks {@see allows()} before it creates a task, so a switch stops new work only.
 *
 * Each job is an automation row (`automations.built_in`), which holds its switch (`is_active`), its steps, its caps
 * and the repositories it leaves out (`excluded_repository_ids`, stored by id, so they survive a rename). The
 * repositories of preview repair live in `repositories.preview_repair_enabled`, which the settings of a repository
 * change too. A row that does not exist yet is made from what the previous release stored in the `settings` table.
 */
class BuiltInAutomations
{
    public function __construct(private readonly ChannelRegistry $channels) {}

    public function isOn(BuiltInAutomation $automation): bool
    {
        return $this->row($automation)->is_active;
    }

    /**
     * The automation row of the job. It is made on first use, so a fresh install and a test need no seeding.
     */
    public function row(BuiltInAutomation $automation): Automation
    {
        return Automation::query()->where('built_in', $automation->value)->first()
            ?? Automation::query()->createOrFirst(['built_in' => $automation->value], $this->attributes($automation));
    }

    /**
     * Makes the rows that are missing.
     *
     * @return list<Automation>
     */
    public function ensureRows(): array
    {
        return array_map($this->row(...), BuiltInAutomation::cases());
    }

    /**
     * Yak's version of the job: its words, its steps and its caps, as the row starts and as a reset brings it back.
     *
     * @return array<string, mixed>
     */
    public function yaksVersion(BuiltInAutomation $automation): array
    {
        return [
            'prompt' => $automation->defaultPrompt(),
            'steps' => $automation->defaultSteps(),
            'guardrails' => $automation->defaultGuardrails() ?: null,
            'outcomes' => $automation->defaultOutcomes(),
            // The Sentry job's runs per day is the team's saved Sentry limit, a setting of its own that a reset keeps.
            'daily_limit' => $automation === BuiltInAutomation::SentryIssues ? SentryPolicy::global()->values['dailyLimit'] : ($automation->defaultGuardrails()['runs_per_day'] ?? 4),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(BuiltInAutomation $automation): array
    {
        $legacy = $this->shape(Setting::query()->where('key', $this->key($automation))->first()?->value);

        return [
            ...$this->yaksVersion($automation),
            'name' => $automation->label(),
            'trigger' => $automation->trigger(),
            'is_active' => $legacy['isOn'],
            'is_draft' => false,
            // Sentry intake starts with the daily limit its team policy already had.
            'daily_limit' => $automation === BuiltInAutomation::SentryIssues ? SentryPolicy::global()->values['dailyLimit'] : ($automation->defaultGuardrails()['runs_per_day'] ?? 4),
            'repository_mode' => RepositoryMode::All,
            'start_mode' => StartMode::ByItself,
            'excluded_repository_ids' => $legacy['excludedRepositoryIds'],
        ];
    }

    public function allows(BuiltInAutomation $automation, Repository $repository): bool
    {
        return $this->isOn($automation) && ! $this->isExcluded($automation, $repository);
    }

    /**
     * Whether the job can start at all on this install. Only Sentry needs a channel of its own.
     */
    public function isConnected(BuiltInAutomation $automation): bool
    {
        return $automation !== BuiltInAutomation::SentryIssues || ($this->channels->for('sentry')?->enabled() ?? false);
    }

    /**
     * The repositories where the job has something to work on.
     *
     * @return Collection<int, Repository>
     */
    public function repositories(BuiltInAutomation $automation): Collection
    {
        return Repository::query()->selectable()->where('is_active', true)
            ->when($automation === BuiltInAutomation::TunePrReviews, fn ($query) => $query->with('configFiles'))
            ->when($automation === BuiltInAutomation::SentryIssues, fn ($query) => $query->whereJsonLength('sentry_projects', '>', 0))
            ->when($automation === BuiltInAutomation::PreviewRepairs, fn ($query) => $query->where('deployments_enabled', true))
            ->orderBy('slug')->get()
            // `.yak/config.yml` can turn reviews on or off over the column; the stored read never calls GitHub.
            ->when($automation === BuiltInAutomation::TunePrReviews, fn (Collection $repositories) => $repositories->filter(fn (Repository $repository): bool => $repository->storedSettings()->reviewEnabled())->values());
    }

    /**
     * The slugs of the repositories the job works in: the ones it can work in and that nobody left out.
     *
     * @return list<string>
     */
    public function allowedSlugs(BuiltInAutomation $automation): array
    {
        return array_values($this->repositories($automation)->reject(fn (Repository $repository): bool => $this->isExcluded($automation, $repository))->map(fn (Repository $repository): string => $repository->slug)->all());
    }

    public function isExcluded(BuiltInAutomation $automation, Repository $repository): bool
    {
        return $automation === BuiltInAutomation::PreviewRepairs
            ? ! $repository->preview_repair_enabled
            : in_array($repository->id, $this->excludedIds($automation), true);
    }

    public function switch(BuiltInAutomation $automation, bool $isOn): void
    {
        $this->change($automation, fn (Automation $row): array => ['is_active' => $isOn]);
    }

    /**
     * A repository that the page did not offer keeps its choice.
     *
     * @param  list<string>  $slugs
     */
    public function exclude(BuiltInAutomation $automation, array $slugs): void
    {
        $offered = $this->repositories($automation);

        if ($automation === BuiltInAutomation::PreviewRepairs) {
            DB::transaction(fn () => $offered->each(fn (Repository $repository) => $repository->update(['preview_repair_enabled' => ! in_array($repository->slug, $slugs, true)])));

            return;
        }

        $this->change($automation, fn (Automation $row): array => ['excluded_repository_ids' => [
            ...array_values(array_diff($this->excludedIds($automation, $row), $offered->modelKeys())),
            ...$offered->whereIn('slug', $slugs)->modelKeys(),
        ]]);
    }

    /**
     * Leaves a trace of work that the switch stopped, so a quiet job never looks like a broken one.
     *
     * @param  array<string, mixed>  $metadata  what the Observations page shows about it
     */
    public function recordStopped(BuiltInAutomation $automation, Repository $repository, string $what, ?string $subject = null, ?string $referenceUrl = null, array $metadata = []): void
    {
        $why = $this->isOn($automation) ? "\"{$automation->label()}\" does not work in {$repository->slug}" : "\"{$automation->label()}\" is off";

        ObservationRecorder::declined(
            source: $automation->value,
            kind: str_replace('-', '_', $automation->value) . '.turned_off',
            summary: "{$what}, but {$why} on the Automations page.",
            repo: $repository->slug,
            subject: $subject,
            referenceUrl: $referenceUrl,
            metadata: $metadata,
        );
    }

    /**
     * A cap of the job as its automation says it (a guardrail value, or for runs per day the daily limit the board
     * saves), or the one Yak ships.
     */
    public function cap(BuiltInAutomation $automation, string $guardrail, int $default, ?Repository $repository = null): int
    {
        if ($guardrail === 'runs_per_day') {
            return app(Guardrails::class)->dailyLimit($this->row($automation), $repository?->slug);
        }

        return app(Guardrails::class)->cap($this->row($automation), $guardrail, $default, $repository);
    }

    /**
     * The Sentry threads Yak starts in a repository each day: the repository's runs per day on the job's board, which is
     * the same number as its Sentry limit and is used in full (Sentry settings allow more than the board's ceiling); then
     * the guardrail `runs_per_day` of the job; then the repository's own Sentry limit; then the runs per day on the board.
     */
    public function sentryDailyLimit(Repository $repository): int
    {
        $row = $this->row(BuiltInAutomation::SentryIssues);
        $ofRepository = ($row->guardrails ?? [])[Guardrails::REPOSITORIES][$repository->slug]['runs_per_day'] ?? null;

        return (is_numeric($ofRepository) ? max(1, (int) $ofRepository) : null)
            ?? app(Guardrails::class)->explicitCap($row, 'runs_per_day')
            ?? SentryPolicy::overridesOf($repository)['dailyLimit']
            ?? max(1, $row->daily_limit);
    }

    /**
     * A repository's Sentry limit and its runs per day on the Sentry job's board are one number, so saving the
     * repository's settings moves the board's.
     */
    public function syncSentryRepositoryLimit(Repository $repository): void
    {
        $row = $this->row(BuiltInAutomation::SentryIssues);
        $guardrails = $row->guardrails ?? [];
        $limit = SentryPolicy::overridesOf($repository)['dailyLimit'];

        if (($guardrails[Guardrails::REPOSITORIES][$repository->slug]['runs_per_day'] ?? null) === $limit) {
            return;
        }

        if ($limit === null) {
            unset($guardrails[Guardrails::REPOSITORIES][$repository->slug]['runs_per_day']);
        } else {
            $guardrails[Guardrails::REPOSITORIES][$repository->slug]['runs_per_day'] = $limit;
        }

        $row->forceFill(['guardrails' => $guardrails])->saveQuietly();
    }

    /**
     * The team Sentry limit and the runs per day on the job's board are one number, so saving either moves both.
     */
    public function syncSentryDailyLimit(int $dailyLimit): void
    {
        $this->row(BuiltInAutomation::SentryIssues)->forceFill(['daily_limit' => $dailyLimit])->saveQuietly();
    }

    /**
     * @return list<int>
     */
    private function excludedIds(BuiltInAutomation $automation, ?Automation $row = null): array
    {
        return ($row ?? $this->row($automation))->excluded_repository_ids ?? [];
    }

    /**
     * @param  callable(Automation): array<string, mixed>  $change
     */
    private function change(BuiltInAutomation $automation, callable $change): void
    {
        DB::transaction(function () use ($automation, $change): void {
            $row = Automation::query()->lockForUpdate()->findOrFail($this->row($automation)->id);
            $row->update($change($row));

            // The previous release reads the switch from the setting, so it is kept in step for one deploy.
            Setting::query()->updateOrCreate(['key' => $this->key($automation)], ['value' => ['isOn' => $row->is_active, 'excludedRepositoryIds' => $row->excluded_repository_ids ?? []]]);
        });
    }

    /**
     * @return array{isOn: bool, excludedRepositoryIds: list<int>}
     */
    private function shape(mixed $value): array
    {
        $value = is_array($value) ? $value : [];

        return ['isOn' => (bool) ($value['isOn'] ?? true), 'excludedRepositoryIds' => array_values(array_map(intval(...), $value['excludedRepositoryIds'] ?? []))];
    }

    private function key(BuiltInAutomation $automation): string
    {
        return "built_in_automations.{$automation->value}";
    }
}
