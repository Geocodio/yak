<?php

namespace App\Services\Automations;

use App\Channels\ChannelRegistry;
use App\Enums\BuiltInAutomation;
use App\Models\Repository;
use App\Models\Setting;
use App\Services\ObservationRecorder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The switch and the repositories of each job that Yak starts by itself. A job is on, in every repository, until an
 * admin says otherwise. Each job asks {@see allows()} before it creates a task, so a switch stops new work only.
 *
 * The repositories of preview repair live in `repositories.preview_repair_enabled`, which the settings of a repository
 * change too. Those of the other jobs are stored by id, so they survive a rename.
 */
class BuiltInAutomations
{
    public function __construct(private readonly ChannelRegistry $channels) {}

    public function isOn(BuiltInAutomation $automation): bool
    {
        return $this->stored($automation)['isOn'];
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
            : in_array($repository->id, $this->stored($automation)['excludedRepositoryIds'], true);
    }

    public function switch(BuiltInAutomation $automation, bool $isOn): void
    {
        $this->change($automation, fn (array $stored): array => ['isOn' => $isOn] + $stored);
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

        $this->change($automation, fn (array $stored): array => ['excludedRepositoryIds' => [
            ...array_values(array_diff($stored['excludedRepositoryIds'], $offered->modelKeys())),
            ...$offered->whereIn('slug', $slugs)->modelKeys(),
        ]] + $stored);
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
     * @return array{isOn: bool, excludedRepositoryIds: list<int>}
     */
    private function stored(BuiltInAutomation $automation): array
    {
        return $this->shape(Setting::query()->where('key', $this->key($automation))->first()?->value);
    }

    /**
     * @param  callable(array{isOn: bool, excludedRepositoryIds: list<int>}): array<string, mixed>  $change
     */
    private function change(BuiltInAutomation $automation, callable $change): void
    {
        DB::transaction(function () use ($automation, $change): void {
            Setting::query()->insertOrIgnore(['key' => $this->key($automation), 'value' => json_encode($this->shape(null)), 'created_at' => now(), 'updated_at' => now()]);
            $row = Setting::query()->where('key', $this->key($automation))->lockForUpdate()->firstOrFail();
            $row->update(['value' => $change($this->shape($row->value))]);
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
