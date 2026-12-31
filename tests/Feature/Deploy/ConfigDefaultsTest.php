<?php

it('ships the documented defaults', function () {
    expect(config()->get([
        'yak.daily_budget_usd', 'yak.max_budget_per_task', 'yak.max_attempts', 'yak.max_turns', 'yak.default_model',
        'yak.large_change_threshold', 'yak.mcp_config_path', 'yak.anthropic_api_key', 'yak.ci_scan.scan_interval_minutes',
        'yak.ci_scan.max_failure_age_hours', 'yak.pr_review.reaction_poll_window_days', 'yak.pr_review.max_findings_per_review',
        'yak.pr_review.enabled_globally', 'yak.channels.sentry.region_url',
    ]))->toBe([
        'yak.daily_budget_usd' => 50.0,
        'yak.max_budget_per_task' => 5.0,
        'yak.max_attempts' => 2,
        'yak.max_turns' => 300,
        'yak.default_model' => 'opus',
        'yak.large_change_threshold' => 200,
        'yak.mcp_config_path' => null,
        'yak.anthropic_api_key' => null,
        'yak.ci_scan.scan_interval_minutes' => 120,
        'yak.ci_scan.max_failure_age_hours' => 48,
        'yak.pr_review.reaction_poll_window_days' => 30,
        'yak.pr_review.max_findings_per_review' => 10,
        'yak.pr_review.enabled_globally' => true,
        'yak.channels.sentry.region_url' => 'https://us.sentry.io',
    ])
        ->and(config('yak.pr_review.default_path_excludes'))->toContain('vendor/**')
        ->and(config('yak.channels.github.app_bot_login'))->not->toBeNull();
});

it('names the driver and the credential fields of each channel', function (string $channel, array $fields) {
    expect(config("yak.channels.{$channel}"))->toHaveKeys(['driver', ...$fields])
        ->and(config("yak.channels.{$channel}.driver"))->toBe($channel);
})->with([
    ['slack', ['bot_token', 'signing_secret']],
    ['linear', ['webhook_secret', 'oauth_client_id', 'oauth_client_secret', 'oauth_redirect_uri', 'oauth_scopes', 'done_state_id', 'cancelled_state_id', 'in_review_state_id']],
    ['sentry', ['auth_token', 'webhook_secret', 'org_slug', 'region_url']],
    ['drone', ['url', 'token']],
    ['github', ['app_id', 'private_key', 'webhook_secret']],
]);

it('reads the number of places on the main server', function (?string $value, int $places) {
    $before = getenv('YAK_ONE_SHOT_PLACES');
    putenv($value === null ? 'YAK_ONE_SHOT_PLACES' : "YAK_ONE_SHOT_PLACES={$value}");

    try {
        expect((require config_path('yak.php'))['sandbox']['one_shot_places'])->toBe($places);
    } finally {
        putenv($before === false ? 'YAK_ONE_SHOT_PLACES' : "YAK_ONE_SHOT_PLACES={$before}");
    }
})->with([[null, 4], ['', 4], ['0', 1], ['7', 7]]);
