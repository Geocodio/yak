<?php

return [
    /*
     * Users allowed to manage Yak system accounts (no owner).
     * Comma separated user ids in YAK_SYSTEM_ACCOUNT_ADMIN_IDS.
     */
    'admin_user_ids' => array_values(array_filter(
        array_map('intval', explode(',', (string) env('YAK_SYSTEM_ACCOUNT_ADMIN_IDS', ''))),
    )),

    /*
     * Models offered until a fetch from the Anthropic Models API has succeeded.
     * The live list is kept by ClaudeModelCatalog and refreshed daily.
     */
    'seed_models' => [
        ['id' => 'claude-fable-5-2', 'family' => 'fable', 'label' => 'Fable 5.2'],
        ['id' => 'claude-opus-5-6', 'family' => 'opus', 'label' => 'Opus 5.6'],
        ['id' => 'claude-sonnet-5-6', 'family' => 'sonnet', 'label' => 'Sonnet 5.6'],
        ['id' => 'claude-haiku-5-5', 'family' => 'haiku', 'label' => 'Haiku 5.5'],
    ],

    /*
     * Context window in tokens by exact model id, as Anthropic documents them. A model missing here
     * uses the default.
     */
    'context_windows' => [
        'claude-fable-5-2' => 1_000_000,
        'claude-opus-5-6' => 1_000_000,
        'claude-opus-5-5' => 1_000_000,
        'claude-sonnet-5-6' => 1_000_000,
        'claude-sonnet-5-5' => 1_000_000,
        'claude-haiku-5-5' => 1_000_000,
    ],

    'default_context_window' => 200_000,

    'expiry_warning_days' => 14,
];
