<?php

namespace App\Services\Automations;

use App\Models\Automation;
use App\Models\Repository;
use App\Models\Setting;

/**
 * The limits of automations, in three layers: what Yak ships, what the team set (`Setting` key `automation_guardrails`
 * as `{defaults: {}, ceilings: {}}`), and what one automation overrides in `automations.guardrails`, never above a ceiling.
 *
 * Keys: runs_per_day, threads_per_run, open_at_once, merge_rate_closed, merge_rate_window, same_work_days,
 * failure_pause, attention_days (whole numbers of at least 1) and event_batch (each, hour or day).
 */
class Guardrails
{
    public const string SETTING_KEY = 'automation_guardrails';

    /** Key inside `automations.guardrails` of the limits one repository changes: `{slug: {key: value}}`. */
    public const string REPOSITORIES = 'repositories';

    /**
     * @var array<string, int|string>
     */
    public const array DEFAULTS = [
        'runs_per_day' => 4,
        'threads_per_run' => 3,
        'open_at_once' => 5,
        'merge_rate_closed' => 3,
        'merge_rate_window' => 5,
        'same_work_days' => 30,
        'failure_pause' => 2,
        'attention_days' => 14,
        'event_batch' => 'day',
    ];

    /**
     * What Yak allows at most, before an admin lowers it. A key that is missing has no ceiling.
     *
     * @var array<string, int>
     */
    public const array CEILINGS = [
        'runs_per_day' => 48,
        'threads_per_run' => 10,
        'open_at_once' => 15,
    ];

    public const array EVENT_BATCHES = ['each', 'hour', 'day'];

    /**
     * The team defaults: what Yak ships, changed by what an admin saved, within the ceilings.
     *
     * @return array<string, int|string>
     */
    public function defaults(): array
    {
        return $this->clamp([...self::DEFAULTS, ...$this->stored()['defaults']]);
    }

    /**
     * The highest value of each limit that has one: what Yak ships, lowered by what an admin saved.
     *
     * @return array<string, int>
     */
    public function ceilings(): array
    {
        $saved = $this->integers($this->stored()['ceilings']);
        $ceilings = self::CEILINGS;

        foreach ($saved as $key => $value) {
            $ceilings[$key] = min($value, self::CEILINGS[$key] ?? $value);
        }

        return $ceilings;
    }

    /**
     * What applies to the automation: its overrides over the team defaults, all within the ceilings.
     *
     * @return array<string, int|string>
     */
    public function for(Automation $automation): array
    {
        /** @var array<string, int|string> */
        return array_diff_key($this->clamp([...$this->defaults(), ...($automation->guardrails ?? [])]), [self::REPOSITORIES => 1]);
    }

    /**
     * One limit of a built-in job for a repository: the override of that repository, else what the board shows for the
     * automation (its override, else the team default), else `$default` (Yak's own value), held between 1 and the team ceiling.
     */
    public function cap(Automation $automation, string $key, int $default, ?Repository $repository = null): int
    {
        $shown = $this->for($automation)[$key] ?? $default;

        return $this->explicitCap($automation, $key, $repository) ?? max(1, min((int) $shown, $this->ceilings()[$key] ?? PHP_INT_MAX));
    }

    /**
     * The runs a day the automation may start: the limit of the repository, else the daily limit of its card, held under the team ceiling.
     */
    public function dailyLimit(Automation $automation, ?string $repository = null): int
    {
        $limit = ($repository === null ? null : $this->repositoryValue($automation, $repository, 'runs_per_day')) ?? $automation->daily_limit;

        return max(1, min($limit, $this->ceilings()['runs_per_day'] ?? PHP_INT_MAX));
    }

    /**
     * The same limit, or null when neither the repository nor the automation sets it.
     */
    public function explicitCap(Automation $automation, string $key, ?Repository $repository = null): ?int
    {
        $own = $automation->guardrails ?? [];
        $value = ($repository === null ? null : $own[self::REPOSITORIES][$repository->slug][$key] ?? null) ?? $own[$key] ?? null;

        return is_numeric($value) ? max(1, min((int) $value, $this->ceilings()[$key] ?? PHP_INT_MAX)) : null;
    }

    /**
     * The limit a repository has of its own, held under the team ceiling; null when it follows the automation.
     */
    public function repositoryValue(Automation $automation, string $repository, string $key): ?int
    {
        $value = ($automation->guardrails ?? [])[self::REPOSITORIES][$repository][$key] ?? null;

        return is_numeric($value) ? max(1, min((int) $value, $this->ceilings()[$key] ?? PHP_INT_MAX)) : null;
    }

    /**
     * Whether the automation has an override that differs from the team defaults.
     */
    public function isCustomized(Automation $automation): bool
    {
        $defaults = $this->defaults();

        foreach ($this->clamp($automation->guardrails ?? []) as $key => $value) {
            if ($key === self::REPOSITORIES || $defaults[$key] !== $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keeps the known keys, casts them and holds each number between 1 and its ceiling. A value that cannot be read is dropped.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function clamp(array $values): array
    {
        $ceilings = $this->ceilings();
        /** @var array<string, mixed> */
        $clamped = [];

        foreach (self::DEFAULTS as $key => $default) {
            if (! array_key_exists($key, $values)) {
                continue;
            }

            $value = $values[$key];

            if ($key === 'event_batch') {
                if (is_string($value) && in_array($value, self::EVENT_BATCHES, true)) {
                    $clamped[$key] = $value;
                }

                continue;
            }

            if (is_numeric($value)) {
                $clamped[$key] = max(1, min((int) $value, $ceilings[$key] ?? PHP_INT_MAX));
            }
        }

        foreach (is_array($values[self::REPOSITORIES] ?? null) ? $values[self::REPOSITORIES] : [] as $slug => $own) {
            $kept = is_array($own) ? array_intersect_key($this->clamp($own), array_flip(['runs_per_day', 'open_at_once'])) : [];

            if ($kept !== []) {
                $clamped[self::REPOSITORIES][$slug] = $kept;
            }
        }

        return $clamped;
    }

    /**
     * Saves the team defaults and ceilings. Ceilings cannot go above what Yak ships.
     *
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $ceilings
     */
    public function saveTeam(array $defaults, array $ceilings): void
    {
        $storedCeilings = $this->integers($ceilings);

        foreach ($storedCeilings as $key => $value) {
            $storedCeilings[$key] = max(1, min($value, self::CEILINGS[$key] ?? $value));
        }

        // The defaults are cut at the new ceilings before they are stored.
        $cut = collect($this->integersAndBatch($defaults))->map(fn (int|string $value, string $key): int|string => is_int($value) && isset($storedCeilings[$key]) ? min($value, $storedCeilings[$key]) : $value)->all();

        Setting::query()->updateOrCreate(['key' => self::SETTING_KEY], ['value' => ['defaults' => $cut, 'ceilings' => $storedCeilings]]);
    }

    /**
     * @return array{defaults: array<string, mixed>, ceilings: array<string, mixed>}
     */
    private function stored(): array
    {
        $value = Setting::query()->where('key', self::SETTING_KEY)->value('value');
        $value = is_array($value) ? $value : [];

        return [
            'defaults' => is_array($value['defaults'] ?? null) ? $value['defaults'] : [],
            'ceilings' => is_array($value['ceilings'] ?? null) ? $value['ceilings'] : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, int>
     */
    private function integers(array $values): array
    {
        $integers = [];

        foreach ($values as $key => $value) {
            if (array_key_exists($key, self::DEFAULTS) && $key !== 'event_batch' && is_numeric($value)) {
                $integers[$key] = max(1, (int) $value);
            }
        }

        return $integers;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, int|string>
     */
    private function integersAndBatch(array $values): array
    {
        $kept = $this->integers($values);

        if (is_string($values['event_batch'] ?? null) && in_array($values['event_batch'], self::EVENT_BATCHES, true)) {
            $kept['event_batch'] = $values['event_batch'];
        }

        return $kept;
    }
}
