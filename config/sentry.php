<?php

use App\Logging\SentryBeforeSend;

// Merged over the sentry/sentry-laravel defaults. Sentry stays off while SENTRY_LARAVEL_DSN is empty.
return [

    'dsn' => env('SENTRY_LARAVEL_DSN'),

    // The image sets this to its commit; a local build leaves it empty, which Sentry should not receive as a release.
    'release' => env('SENTRY_RELEASE') ?: null,

    // The dashboard's browser errors go to this project. Empty keeps the browser SDK off.
    'frontend_dsn' => env('SENTRY_FRONTEND_DSN') ?: null,

    // Errors only unless a sample rate is set.
    'traces_sample_rate' => (float) env('SENTRY_TRACES_SAMPLE_RATE', 0),

    'send_default_pii' => false,

    // Webhook and internal request bodies carry secrets and signatures.
    'max_request_body_size' => 'never',

    // The SDK copies the arguments of every stack frame; without a limit a large list is copied whole each time.
    'max_breadth' => 100,

    // Warning lines on the yak log channel (a failed git push, for example) become Sentry events too.
    'yak_log_warnings' => (bool) env('SENTRY_YAK_LOG_WARNINGS', true),

    'before_send' => [SentryBeforeSend::class, 'handle'],

];
