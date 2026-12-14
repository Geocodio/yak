<?php

namespace App\Support;

/**
 * Where an observation came from, as the page names and filters it. Both CI intakes are one source to a person.
 */
final class ObservationSource
{
    /** @var array<string, array{label: string, sources: list<string>}> */
    private const array GROUPS = [
        'ci' => ['label' => 'CI', 'sources' => ['flaky-test', 'ci-failure']],
        'previews' => ['label' => 'Previews', 'sources' => ['preview-repair']],
        'sentry' => ['label' => 'Sentry', 'sources' => ['sentry']],
        'email' => ['label' => 'Email', 'sources' => ['email']],
    ];

    public static function group(string $source): string
    {
        foreach (self::GROUPS as $group => ['sources' => $sources]) {
            if (in_array($source, $sources, true)) {
                return $group;
            }
        }

        return $source;
    }

    public static function label(string $source): string
    {
        return self::GROUPS[self::group($source)]['label'] ?? ucfirst(str_replace(['-', '_'], ' ', $source));
    }

    /**
     * @return list<string>
     */
    public static function sourcesIn(string $group): array
    {
        return self::GROUPS[$group]['sources'] ?? [$group];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(
            fn (string $group): array => ['value' => $group, 'label' => self::GROUPS[$group]['label']],
            array_keys(self::GROUPS),
        );
    }
}
