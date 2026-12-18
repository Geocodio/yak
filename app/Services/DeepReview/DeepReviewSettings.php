<?php

namespace App\Services\DeepReview;

use App\Models\Repository;
use App\Models\Setting;
use App\Services\Settings\EditableSettings;

/**
 * The values the deep review is run with, from the first layer that has one: what is saved for the repository, what an
 * admin saved for every repository, then `config/yak.php` (the env defaults). Only the values below can be saved;
 * the shared-account cap applies to every repository, so a repository cannot override it. The planner and the runner
 * read their values here and nowhere else.
 *
 * A saved layer holds only the values that differ from the layer below it, in the shape of {@see Resolved}, with every
 * key optional.
 *
 * @phpstan-type SpecialistSettings array{model: string, runs: int, repeat_on_critical: bool, enabled: bool}
 * @phpstan-type Resolved array{large_change_lines: int, max_account_usage: float, risk_trigger: bool, specialists: array<string, SpecialistSettings>}
 * @phpstan-type Layer array{large_change_lines?: int, max_account_usage?: float, risk_trigger?: bool, specialists?: array<string, array{model?: string, runs?: int, repeat_on_critical?: bool, enabled?: bool}>}
 */
final class DeepReviewSettings
{
    public const GLOBAL_KEY = 'pr_review.deep';

    /** The values a repository may override. */
    public const REPOSITORY_FIELDS = ['large_change_lines', 'risk_trigger', 'specialists'];

    /**
     * @return Resolved
     */
    public function defaults(): array
    {
        $specialists = [];

        foreach ((array) config('yak.pr_review.deep.specialists') as $name => $definition) {
            $specialists[(string) $name] = [
                'model' => (string) $definition['model'],
                'runs' => max(1, (int) ($definition['runs'] ?? 1)),
                'repeat_on_critical' => (bool) ($definition['repeat_on_critical'] ?? false),
                'enabled' => true,
            ];
        }

        return [
            'large_change_lines' => (int) config('yak.pr_review.deep.large_change_lines'),
            'max_account_usage' => (float) config('yak.pr_review.deep.max_account_usage'),
            'risk_trigger' => true,
            'specialists' => $specialists,
        ];
    }

    /**
     * What an admin saved for every repository.
     *
     * @return Layer
     */
    public function saved(): array
    {
        $saved = app(EditableSettings::class)->overrides()[self::GLOBAL_KEY] ?? [];

        return is_array($saved) ? $saved : [];
    }

    /**
     * What is saved for one repository.
     *
     * @return Layer
     */
    public function overridesOf(Repository $repository): array
    {
        return $repository->pr_review_deep_overrides ?? [];
    }

    /**
     * @return Resolved
     */
    public function resolve(?Repository $repository = null): array
    {
        $resolved = $this->merge($this->defaults(), $this->saved());

        return $repository === null ? $resolved : $this->merge($resolved, $this->overridesOf($repository));
    }

    /**
     * What every repository runs with unless it overrides: the saved values over the config ones.
     *
     * @return Resolved
     */
    public function global(): array
    {
        return $this->resolve(null);
    }

    /**
     * Saves the values for every repository. A value equal to its config default is dropped, so the config keeps
     * deciding it.
     *
     * @param  array<string, mixed>  $input
     */
    public function storeGlobal(array $input): void
    {
        $layer = $this->withoutValuesOf($this->defaults(), $this->normalize($input, false));

        if ($layer === []) {
            Setting::query()->where('key', self::GLOBAL_KEY)->delete();
        } else {
            Setting::query()->updateOrCreate(['key' => self::GLOBAL_KEY], ['value' => $layer]);
        }

        app(EditableSettings::class)->refresh();
    }

    /**
     * Replaces what is saved for a repository with exactly these values; a value left out follows the global one.
     *
     * @param  array<string, mixed>  $input
     */
    public function storeRepository(Repository $repository, array $input): void
    {
        $layer = $this->normalize($input, true);

        $repository->update(['pr_review_deep_overrides' => $layer === [] ? null : $layer]);
    }

    /**
     * Writes a few values over what a repository, or every repository, already saves.
     *
     * @param  array<string, mixed>  $change
     */
    public function change(array $change, ?Repository $repository): void
    {
        if ($repository === null) {
            $this->storeGlobal(array_replace_recursive($this->saved(), $change));
        } else {
            $this->storeRepository($repository, array_replace_recursive($this->overridesOf($repository), $change));
        }
    }

    /**
     * Keeps only the values a layer may hold, in the types the planner reads. A specialist that does not exist is dropped.
     *
     * @param  array<string, mixed>  $input
     * @return Layer
     */
    public function normalize(array $input, bool $isRepository): array
    {
        $layer = [];

        if (isset($input['large_change_lines']) && is_numeric($input['large_change_lines'])) {
            $layer['large_change_lines'] = max(1, (int) $input['large_change_lines']);
        }

        if (! $isRepository && isset($input['max_account_usage']) && is_numeric($input['max_account_usage'])) {
            $layer['max_account_usage'] = min(1.0, max(0.0, (float) $input['max_account_usage']));
        }

        if (isset($input['risk_trigger'])) {
            $layer['risk_trigger'] = filter_var($input['risk_trigger'], FILTER_VALIDATE_BOOLEAN);
        }

        $known = array_keys($this->defaults()['specialists']);

        foreach ((array) ($input['specialists'] ?? []) as $name => $values) {
            if (! in_array($name, $known, true) || ! is_array($values)) {
                continue;
            }

            $specialist = [];

            if (isset($values['model']) && is_string($values['model']) && $values['model'] !== '') {
                $specialist['model'] = $values['model'];
            }

            if (isset($values['runs']) && is_numeric($values['runs'])) {
                $specialist['runs'] = min(10, max(1, (int) $values['runs']));
            }

            if (isset($values['repeat_on_critical'])) {
                $specialist['repeat_on_critical'] = filter_var($values['repeat_on_critical'], FILTER_VALIDATE_BOOLEAN);
            }

            if (isset($values['enabled'])) {
                $specialist['enabled'] = filter_var($values['enabled'], FILTER_VALIDATE_BOOLEAN);
            }

            if ($specialist !== []) {
                $layer['specialists'][(string) $name] = $specialist;
            }
        }

        return $layer;
    }

    /**
     * @param  Resolved  $base
     * @param  Layer  $layer
     * @return Resolved
     */
    private function merge(array $base, array $layer): array
    {
        $base['large_change_lines'] = $layer['large_change_lines'] ?? $base['large_change_lines'];
        $base['max_account_usage'] = $layer['max_account_usage'] ?? $base['max_account_usage'];
        $base['risk_trigger'] = $layer['risk_trigger'] ?? $base['risk_trigger'];

        foreach ($layer['specialists'] ?? [] as $name => $values) {
            if (isset($base['specialists'][$name])) {
                $base['specialists'][$name] = [...$base['specialists'][$name], ...$values];
            }
        }

        return $base;
    }

    /**
     * @param  Resolved  $base
     * @param  Layer  $layer
     * @return Layer
     */
    private function withoutValuesOf(array $base, array $layer): array
    {
        foreach (['large_change_lines', 'max_account_usage', 'risk_trigger'] as $key) {
            if (array_key_exists($key, $layer) && $layer[$key] === $base[$key]) {
                unset($layer[$key]);
            }
        }

        foreach ($layer['specialists'] ?? [] as $name => $values) {
            $layer['specialists'][$name] = array_filter($values, fn (mixed $value, string $key): bool => $value !== $base['specialists'][$name][$key], ARRAY_FILTER_USE_BOTH);

            if ($layer['specialists'][$name] === []) {
                unset($layer['specialists'][$name]);
            }
        }

        if (($layer['specialists'] ?? null) === []) {
            unset($layer['specialists']);
        }

        return $layer;
    }
}
