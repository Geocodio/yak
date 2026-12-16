<?php

namespace App\Channels\Sentry;

use App\Models\Repository;
use App\Models\Setting;

/**
 * Which Sentry issues Yak turns into threads, for one repository: the global values with the repository's own
 * overrides on top. A field the repository leaves null follows the global value, and an unset global value follows
 * {@see self::DEFAULTS}.
 *
 * The array shape is the source of truth for `SentryPolicyValues` in `resources/js/types/automations.ts`.
 *
 * @phpstan-type PolicyValues array{minimumLevel: 'warning'|'error'|'fatal', eventCount: int, window: '1h'|'1d'|'1w'|'30d', dailyLimit: int, includeBacklog: bool}
 */
final readonly class SentryPolicy
{
    public const string SETTING_KEY = 'sentry_policy';

    /** @var PolicyValues */
    public const array DEFAULTS = ['minimumLevel' => 'error', 'eventCount' => 5, 'window' => '1d', 'dailyLimit' => 5, 'includeBacklog' => true];

    /** @var list<string> */
    public const array LEVELS = ['warning', 'error', 'fatal'];

    /** @var list<string> */
    public const array WINDOWS = ['1h', '1d', '1w', '30d'];

    /** Sentry's numeric issue levels. */
    private const array LEVEL_NUMBERS = ['warning' => 30, 'error' => 40, 'fatal' => 50];

    /**
     * @param  PolicyValues  $values
     */
    private function __construct(public array $values) {}

    /**
     * The global values, with the defaults under them.
     */
    public static function global(): self
    {
        $stored = Setting::query()->where('key', self::SETTING_KEY)->first()?->value;

        return new self(self::merge(self::DEFAULTS, is_array($stored) ? $stored : []));
    }

    public static function for(Repository $repository): self
    {
        return new self(self::merge(self::global()->values, $repository->sentry_policy ?? []));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function saveGlobal(array $values): void
    {
        Setting::query()->updateOrCreate(['key' => self::SETTING_KEY], ['value' => self::merge(self::DEFAULTS, $values)]);
    }

    /**
     * A repository's override as it is stored: only the fields it sets, or null when it sets none.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|null
     */
    public static function overrides(array $input): ?array
    {
        $set = array_filter(array_intersect_key($input, self::DEFAULTS), fn (mixed $value): bool => $value !== null);

        return $set === [] ? null : $set;
    }

    /**
     * A repository's override with every field present, null where it follows the global value.
     *
     * @return array<string, mixed>
     */
    public static function overridesOf(Repository $repository): array
    {
        return array_merge(array_fill_keys(array_keys(self::DEFAULTS), null), array_intersect_key($repository->sentry_policy ?? [], self::DEFAULTS));
    }

    public function levelNumber(): int
    {
        return self::LEVEL_NUMBERS[$this->values['minimumLevel']];
    }

    /**
     * The levels at or above the minimum, as the issue search names them.
     *
     * @return list<string>
     */
    public function levels(): array
    {
        return array_values(array_filter(self::LEVELS, fn (string $level): bool => self::LEVEL_NUMBERS[$level] >= $this->levelNumber()));
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $overrides
     * @return PolicyValues
     */
    private static function merge(array $base, array $overrides): array
    {
        /** @var PolicyValues */
        return array_merge($base, array_filter(array_intersect_key($overrides, self::DEFAULTS), fn (mixed $value): bool => $value !== null));
    }
}
