<?php

namespace App\Http\Resources;

use App\Services\Sandboxes\SandboxPlacement;
use App\Services\Settings\EditableSettings;
use App\Services\Threads\SandboxCapacity;

/**
 * The Limits page's settings, grouped as the page shows them. Mirrors resources/js/types/limits.ts.
 */
final class LimitsData
{
    /**
     * @return list<array{
     *     id: string,
     *     title: string,
     *     description: string|null,
     *     settings: list<array{id: string, label: string, help: string|null, unit: string|null, type: 'int'|'decimal'|'bool', min: int|float|null, max: int|float|null, default: int|float|bool, value: int|float|bool, isOverridden: bool}>
     * }>
     */
    public static function groups(EditableSettings $settings): array
    {
        $groups = [];

        foreach (EditableSettings::GROUP_ORDER as $groupId) {
            $rows = [];

            foreach ($settings->definitions() as $definition) {
                if ($definition['group'] !== $groupId) {
                    continue;
                }

                $rows[] = [
                    'id' => $definition['id'],
                    'label' => $definition['label'],
                    'help' => $definition['help'],
                    'unit' => $definition['unit'],
                    'type' => $definition['type'],
                    'min' => $definition['min'],
                    'max' => $definition['max'],
                    'default' => $settings->defaultValue($definition),
                    'value' => $settings->currentValue($definition),
                    'isOverridden' => $settings->isOverridden($definition),
                ];
            }

            $groups[] = ['id' => $groupId, 'title' => EditableSettings::GROUPS[$groupId]['title'], 'description' => self::description($groupId), 'settings' => $rows];
        }

        return $groups;
    }

    /** With more than one server that takes threads, the sandboxes group says how many places they have together. */
    private static function description(string $groupId): ?string
    {
        $servers = $groupId === 'sandboxes' ? app(SandboxPlacement::class)->serversTakingThreads() : [];

        if (count($servers) < 2) {
            return EditableSettings::GROUPS[$groupId]['description'];
        }

        $places = array_sum(array_map(app(SandboxCapacity::class)->awakeCap(...), $servers));

        return "Every awake sandbox holds memory on its server, even when it is paused. There are {$places} places on " . count($servers) . ' servers. The limit of awake sandboxes here is for the main server, and for each server without its own limit.';
    }
}
