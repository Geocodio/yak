<?php

namespace App\Http\Resources;

use App\Models\Repository;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\DeepReview\DeepReviewSettings;

/**
 * The deep review values a settings page edits, with the two layers below them. The array shape is the source of
 * truth for `DeepReviewSettings` in `resources/js/types/reviewSettings.ts`.
 *
 * `defaults` are the config (env) values, `global` what every repository runs with, and `overrides` what is saved at
 * the level of the page: for the global page the saved global values, for a repository its own.
 *
 * @phpstan-import-type Resolved from DeepReviewSettings
 * @phpstan-import-type Layer from DeepReviewSettings
 *
 * @phpstan-type DeepReviewSettingsProps array{
 *     defaults: Resolved,
 *     global: Resolved,
 *     overrides: Layer,
 *     specialists: list<array{name: string, isOptional: bool}>,
 *     models: list<array{value: string, label: string}>,
 * }
 */
final class DeepReviewSettingsData
{
    /**
     * @return DeepReviewSettingsProps
     */
    public static function for(?Repository $repository): array
    {
        $settings = app(DeepReviewSettings::class);
        $models = [];

        foreach (app(ClaudeModelCatalog::class)->families() as $family) {
            $models[] = ['value' => $family['latest']['value'], 'label' => $family['latest']['label']];

            foreach ($family['older'] as $older) {
                $models[] = ['value' => $older['value'], 'label' => $older['label']];
            }
        }

        return [
            'defaults' => $settings->defaults(),
            'global' => $settings->global(),
            'overrides' => $repository === null ? $settings->saved() : $settings->overridesOf($repository),
            'specialists' => array_map(
                fn (string $name): array => ['name' => $name, 'isOptional' => ! (bool) config("yak.pr_review.deep.specialists.{$name}.always", false)],
                array_keys($settings->defaults()['specialists']),
            ),
            'models' => $models,
        ];
    }
}
