<?php

use App\Channels\Drone\DroneChannel;
use App\Channels\Email\EmailChannel;
use App\Channels\GitHub\GitHubChannel;
use App\Channels\Linear\LinearChannel;
use App\Channels\Sentry\SentryChannel;
use App\Channels\Slack\SlackChannel;

return [

    /*
    |--------------------------------------------------------------------------
    | CLI Protocol
    |--------------------------------------------------------------------------
    */

    'cli' => [
        'protocol' => 2,
        'min_protocol' => 1,
    ],

    'app' => [
        'protocol' => 1,
        'min_protocol' => 1,
    ],

    // Shown to the app when it discovers this instance; falls back to the application name.
    'instance_name' => env('YAK_INSTANCE_NAME'),

    // The running image, shown at the bottom of the sidebar. Both are null outside a built image: the image names its
    // commit, and the entrypoint writes the time when a new container starts for the first time.
    'version' => [
        'is_visible' => true,
        'commit' => env('SENTRY_RELEASE') ?: null,
        'deployed_at' => is_readable('/etc/yak-deployed-at') ? (trim((string) file_get_contents('/etc/yak-deployed-at')) ?: null) : null,
    ],

    // While this file is there, the queue workers of this container take no job. The entrypoint makes it, a deploy removes it.
    'hold_jobs_file' => '/etc/yak-holds-jobs',

    // Read by the app API to tell the phone whether push works; the sender reads the same values.
    // The .p8 key is multi-line, so it lives in a file and only its path is configuration.
    'apns' => [
        'key_path' => env('YAK_APNS_KEY_PATH'),
        'key_id' => env('YAK_APNS_KEY_ID'),
        'team_id' => env('YAK_APNS_TEAM_ID'),
        'bundle_id' => env('YAK_APNS_BUNDLE_ID'),
        'environment' => env('YAK_APNS_ENVIRONMENT', 'production'),
    ],

    'mac_download_url' => env('YAK_MAC_DOWNLOAD_URL') ?: null,

    'pairing' => [
        'code_ttl_seconds' => 120,
        'idle_days' => 90,
    ],

    'teleport' => [
        'marketplace' => env('YAK_TELEPORT_MARKETPLACE', 'Geocodio/yak'),
        'expiry_minutes' => (int) env('YAK_TELEPORT_EXPIRY_MINUTES', 30),
        // The prepare job asks GitHub for the pushed heads this many times, this many seconds apart.
        'push_check_attempts' => (int) env('YAK_TELEPORT_PUSH_CHECK_ATTEMPTS', 6),
        'push_check_seconds' => (int) env('YAK_TELEPORT_PUSH_CHECK_SECONDS', 5),
        'slot_wait_minutes' => (int) env('YAK_TELEPORT_SLOT_WAIT_MINUTES', 20),
        'slot_poll_seconds' => (int) env('YAK_TELEPORT_SLOT_POLL_SECONDS', 5),
        'held_event_tint_hours' => (int) env('YAK_TELEPORT_HELD_EVENT_TINT_HOURS', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Budget Configuration
    |--------------------------------------------------------------------------
    */

    'daily_budget_usd' => (float) env('YAK_DAILY_BUDGET_USD', 50),

    'max_budget_per_task' => (float) env('YAK_MAX_BUDGET_PER_TASK', 5),

    /*
    |--------------------------------------------------------------------------
    | Task Execution
    |--------------------------------------------------------------------------
    */

    'max_attempts' => (int) env('YAK_MAX_ATTEMPTS', 2),

    'max_turns' => (int) env('YAK_MAX_TURNS', 300),

    /*
    |--------------------------------------------------------------------------
    | Message Attachments
    |--------------------------------------------------------------------------
    |
    | Files attached to a dashboard message (new task, reply, steering or
    | follow-up). Keep max_files * max_file_kb under PHP's post_max_size
    | and nginx's client_max_body_size (docker/php.ini, NGINX_CLIENT_MAX_BODY_SIZE in the Dockerfile).
    |
    */

    'attachments' => [
        'max_files' => (int) env('YAK_ATTACHMENTS_MAX_FILES', 8),
        'max_file_kb' => (int) env('YAK_ATTACHMENTS_MAX_FILE_KB', 10240),
    ],

    // A family alias follows the newest model of that family; an exact model id pins one.
    'default_model' => env('YAK_DEFAULT_MODEL', 'opus'),

    // Emit an extra "starting work" progress notification when the
    // agent picks up a task. Closes the silent gap between ack and
    // first push. Linear's Agent Activity UI is designed for progress;
    // Slack gets it as an extra in-thread reply. Default on.
    'emit_start_progress' => (bool) env('YAK_EMIT_START_PROGRESS', true),

    // Intent classifier: when a task comes in without an explicit
    // `research:` prefix, a cheap Haiku call decides Fix vs Research.
    // Disable for tests that don't want to mock the AI SDK.
    'intent_classifier' => [
        'enabled' => (bool) env('YAK_INTENT_CLASSIFIER_ENABLED', true),
    ],

    // Description summarizer: long task descriptions get a cheap Haiku
    // summary at intake for the condensed thread view. Disable for
    // tests that don't want to mock the AI SDK.
    'description_summarizer' => [
        'enabled' => (bool) env('YAK_DESCRIPTION_SUMMARIZER_ENABLED', true),
    ],

    // PR title writer: a cheap Haiku pass turns the raw task request and
    // result summary into a commit-style PR title. Disable for tests
    // that don't want to mock the AI SDK.
    'pr_title_writer' => [
        'enabled' => (bool) env('YAK_PR_TITLE_WRITER_ENABLED', true),
    ],

    // Thread title writer: a cheap Haiku pass names every thread when work
    // starts and again when a plan is proposed. Disable for tests that don't
    // want to mock the AI SDK.
    'thread_title_writer' => [
        'enabled' => (bool) env('YAK_THREAD_TITLE_WRITER_ENABLED', true),
    ],

    'large_change_threshold' => (int) env('YAK_LARGE_CHANGE_THRESHOLD', 200),

    'git_user_name' => env('YAK_GIT_USER_NAME', 'Yak'),

    'git_user_email' => env('YAK_GIT_USER_EMAIL', 'yak@noreply.github.com'),

    // Env vars to forward from the container to the sandboxed agent process.
    // Comma-separated list of var names (e.g. "NODE_AUTH_TOKEN,NPM_TOKEN").
    'agent_passthrough_env' => env('YAK_AGENT_PASSTHROUGH_ENV', ''),

    /*
    |--------------------------------------------------------------------------
    | Datasets
    |--------------------------------------------------------------------------
    |
    | A repo declares a dataset in `.yak/config.yml`; Yak downloads it into
    | one Incus volume per repo, with a command or from an S3-compatible store. The S3
    | credential is only ever handed to the one-shot data sandbox.
    |
    */

    'datasets' => [
        's3' => [
            'endpoint' => env('YAK_DATASETS_S3_ENDPOINT'),
            'region' => env('YAK_DATASETS_S3_REGION', 'us-east-1'),
            'bucket' => env('YAK_DATASETS_S3_BUCKET'),
            'access_key' => env('YAK_DATASETS_S3_ACCESS_KEY'),
            'secret' => env('YAK_DATASETS_S3_SECRET'),
            'use_path_style_endpoint' => (bool) env('YAK_DATASETS_S3_PATH_STYLE', true),
        ],
        'fetch_timeout_minutes' => (int) env('YAK_DATASETS_FETCH_TIMEOUT_MINUTES', 720),
    ],

    /*
    |--------------------------------------------------------------------------
    | Sandbox Configuration (Incus)
    |--------------------------------------------------------------------------
    |
    | Sandboxed task execution uses Incus system containers with ZFS
    | copy-on-write snapshots. Each task gets its own isolated container
    | with its own Docker daemon, network namespace, and filesystem.
    |
    */

    'sandbox' => [
        // The prebuilt agent runner (yak-runner.tgz + version) the Docker image carries.
        // A sandbox whose /opt/yak-runner/.version differs gets it pushed before a runner starts.
        'runner_bundle_path' => env('YAK_RUNNER_BUNDLE_PATH', '/opt/yak-runner-bundle'),
        'enabled' => (bool) env('YAK_SANDBOX_ENABLED', true),
        'base_template' => env('YAK_SANDBOX_BASE_TEMPLATE', 'yak-base'),
        'snapshot_name' => env('YAK_SANDBOX_SNAPSHOT_NAME', 'ready'),

        // Bump this integer whenever `ansible/roles/incus/tasks/main.yml`
        // changes the yak-base image in a way repo templates must inherit
        // (new system packages, browser engine, language runtimes, etc.).
        // The matching `yak_sandbox_base_version` var in Ansible must be
        // bumped in the same commit. On the next task clone, any repo
        // template whose stored `sandbox_base_version` differs gets
        // destroyed and re-provisioned from the fresh yak-base.
        'base_version' => (int) env('YAK_SANDBOX_BASE_VERSION', 15),

        // Hash of the installation's own yak-base extras script
        // (`yak_sandbox_base_extras` in Ansible), empty when it has none.
        // A repo template built with a different hash is re-provisioned
        // the same way as one built from an older base_version.
        'base_extras_hash' => (string) env('YAK_SANDBOX_BASE_EXTRAS_HASH', ''),

        // One line on the tools that script installs and what each is for.
        // The system prompt shows it, so the agent knows they are there.
        'base_extras_description' => (string) env('YAK_SANDBOX_BASE_EXTRAS_DESCRIPTION', ''),

        'cpu_limit' => (int) env('YAK_SANDBOX_CPU_LIMIT', 4),
        'memory_limit' => env('YAK_SANDBOX_MEMORY_LIMIT', '8GB'),
        // The larger limit a sandbox gets when it runs out of memory a second time in one turn, when the host has room for it.
        'oom_retry_memory_limit' => env('YAK_SANDBOX_OOM_RETRY_MEMORY_LIMIT', '12GB'),
        'disk_limit' => env('YAK_SANDBOX_DISK_LIMIT', '30GB'),
        'workspace_path' => env('YAK_SANDBOX_WORKSPACE_PATH', '/workspace'),
        // Start a sandbox while a person types a new thread, so the thread finds one running. Off: every thread starts its own.
        'warm_while_typing' => (bool) env('YAK_SANDBOX_WARM_WHILE_TYPING', true),
        // A family alias, resolved to the newest model of that family when a child starts.
        'default_child_model' => env('YAK_SANDBOX_DEFAULT_CHILD_MODEL', 'sonnet'),
        'results_path' => env('YAK_SANDBOX_RESULTS_PATH', '/results'),
        'claude_config_source' => env('YAK_SANDBOX_CLAUDE_CONFIG', '/home/yak/.claude'),

        // Host directory where Claude session transcripts are persisted
        // between sandboxes, so follow-ups can `--resume` a session whose
        // original sandbox is long gone.
        'session_transcript_path' => env('YAK_SESSION_TRANSCRIPT_PATH', storage_path('app/claude-sessions')),
        'docker_config_source' => env('YAK_SANDBOX_DOCKER_CONFIG', '/home/yak/.docker/config.json'),
        'network' => env('YAK_SANDBOX_NETWORK', 'yak-sandbox'),
        'cleanup_after_hours' => (int) env('YAK_SANDBOX_CLEANUP_HOURS', 24),
        // Names of the runner servers besides the main one, comma-separated (e.g. "runner-1,runner-2").
        'servers' => env('YAK_SANDBOX_SERVERS', ''),
        // The sandbox network of each runner, comma-separated (e.g. "runner-1=10.101.0.0/24"). Yak takes no other sandbox address from it.
        'networks' => env('YAK_SANDBOX_NETWORKS', ''),
        // How old a runner server's host reading may be before the server counts as not answering.
        'server_reading_seconds' => (int) env('YAK_SANDBOX_SERVER_READING_SECONDS', 30),
        // How long a runner server gives no reading before it counts as lost: a review runs again on another server, and a thread says so.
        'server_lost_seconds' => (int) (env('YAK_SANDBOX_SERVER_LOST_SECONDS') ?: 120),
        // How long the thread of an automation waits for its server before Yak rebuilds the sandbox on another one. Nobody is there to press the button.
        'automation_rebuild_seconds' => (int) (env('YAK_SANDBOX_AUTOMATION_REBUILD_SECONDS') ?: 600),
        'incus_pool' => env('YAK_SANDBOX_INCUS_POOL', 'default'),
        'ready_timeout_seconds' => (int) env('YAK_SANDBOX_READY_TIMEOUT_SECONDS', 60),
        // How many PR reviews and repository setups run on the main server at the same time.
        'one_shot_places' => max(1, (int) (env('YAK_ONE_SHOT_PLACES', 4) === '' ? 4 : env('YAK_ONE_SHOT_PLACES', 4))),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Configuration
    |--------------------------------------------------------------------------
    */

    'mcp_config_path' => env('YAK_MCP_CONFIG_PATH'),

    // SSH host the Settings > MCP servers page shows for running `yak-mcp`
    // commands directly on the box (e.g. to complete a login without going
    // through the browser flow). Null hides the ssh prefix and shows a hint
    // to configure it instead.
    'ssh_host' => env('YAK_SSH_HOST'),

    // Docker container name used in the same page's ssh command hints.
    'container_name' => env('YAK_CONTAINER_NAME', 'yak'),

    /*
    |--------------------------------------------------------------------------
    | Claude Code plugin / skill paths
    |--------------------------------------------------------------------------
    |
    | Paths inside the Yak container where Claude Code stores user-scoped
    | plugin state and Ansible-provisioned skills. Both sit under
    | CLAUDE_CONFIG_DIR and follow Claude Code's conventions.
    */

    'plugins_dir' => env('YAK_PLUGINS_DIR', env('CLAUDE_CONFIG_DIR', '/home/yak/.claude') . '/plugins'),

    'skills_dir' => env('YAK_SKILLS_DIR', env('CLAUDE_CONFIG_DIR', '/home/yak/.claude') . '/skills'),

    /*
    |--------------------------------------------------------------------------
    | Skills marketplace GitHub token
    |--------------------------------------------------------------------------
    |
    | Optional override used when the host-side `claude` CLI clones a private
    | plugin marketplace. Leave unset to use the GitHub App installation
    | token, which covers every repo the Yak app is installed on. Set it to a
    | PAT only for marketplaces outside that installation.
    */

    'skills_github_token' => env('YAK_SKILLS_GITHUB_TOKEN'),

    /*
    |--------------------------------------------------------------------------
    | Recommended plugins
    |--------------------------------------------------------------------------
    |
    | Plugin names highlighted in the Skills page "Recommended" section when
    | not yet installed. Order here is the display order.
    */

    'recommended_plugins' => [
        'code-review',
        'pr-review-toolkit',
        'security-guidance',
        'feature-dev',
        'code-simplifier',
        'commit-commands',
        'context7',
        'playwright',
        'sentry',
    ],

    /*
    |--------------------------------------------------------------------------
    | API Keys
    |--------------------------------------------------------------------------
    */

    'anthropic_api_key' => env('ANTHROPIC_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | CI Scan Configuration
    |--------------------------------------------------------------------------
    */

    // How long a pushed commit gets to show any CI activity on GitHub before Yak opens the pull request. A branch that
    // no workflow can run on does not wait at all.
    'ci_start_grace_seconds' => (int) env('YAK_CI_START_GRACE_SECONDS', 180),

    'ci_timeout_minutes' => (int) env('YAK_CI_TIMEOUT_MINUTES', 30),

    // Hard ceiling for a task in awaiting_ci while GitHub still reports a
    // queued or running workflow. Past ci_timeout_minutes the task keeps
    // waiting until this many minutes after its last push.
    'ci_max_wait_minutes' => (int) env('YAK_CI_MAX_WAIT_MINUTES', 180),

    // yak:recover-stopped-tasks only touches tasks Yak itself stopped within
    // window_hours, and acts at most max_attempts times per task.
    'self_recovery' => [
        'window_hours' => (int) env('YAK_SELF_RECOVERY_WINDOW_HOURS', 24),
        'max_attempts' => (int) env('YAK_SELF_RECOVERY_MAX_ATTEMPTS', 1),
    ],

    'video' => [
        // Where VideoRenderer stages clips for Remotion. Must be writable by
        // the queue worker user (www-data); /app/video/public is root-owned
        // in the image, which broke every render from 2026-08-12 to 08-28.
        'render_staging_path' => env('YAK_VIDEO_RENDER_STAGING_PATH', storage_path('app/private/render')),
        // Days after a successful render before raw footage is pruned.
        'raw_retention_days' => (int) env('YAK_VIDEO_RAW_RETENTION_DAYS', 30),
        // Duration gate for RenderQaCheck (spec §7). Configurable so the
        // fixture-sized end-to-end render can assert the gate without
        // weakening the production floor.
        'duration_bounds' => [
            (int) env('YAK_VIDEO_MIN_SECONDS', 10),
            (int) env('YAK_VIDEO_MAX_SECONDS', 120),
        ],
        // Shoot viewport handed to `yak-browser shoot --width/--height`.
        'width' => (int) env('YAK_VIDEO_WIDTH', 1440),
        'height' => (int) env('YAK_VIDEO_HEIGHT', 900),
        // Spec §9 neutral defaults. Wave 3 replaces this with a settings
        // row; until then VideoRenderer passes these straight through as
        // the composition's `theme` prop. VideoThemeConfigTest asserts
        // they still equal `timeline.ts --theme-defaults`.
        'theme' => [
            'colors' => [
                'background' => '#f5f0e8',
                'surface' => '#3d4f5f',
                'ink' => '#1f2428',
                'muted' => '#4e5049',
                'accent' => '#c4744a',
                'done' => '#7a8c5e',
                'captionBg' => 'rgba(31,36,40,0.92)',
            ],
            'fonts' => [
                'display' => 'Bricolage Grotesque',
                'body' => 'Instrument Sans',
                'mono' => 'JetBrains Mono',
            ],
            'logo' => null,
        ],
        // Optional narration (spec §6). With no ELEVENLABS_API_KEY the
        // walkthrough renders captions-only; nothing else changes.
        'elevenlabs' => [
            'api_key' => env('ELEVENLABS_API_KEY'),
            'voice_id' => env('ELEVENLABS_VOICE_ID', 'UgBBYS2sOqTuMpoF3BR0'),
            'model_id' => 'eleven_multilingual_v2',
        ],
    ],

    'ci_scan' => [
        'scan_interval_minutes' => (int) env('YAK_SCAN_INTERVAL_MINUTES', 120),
        'max_failure_age_hours' => (int) env('YAK_MAX_FAILURE_AGE_HOURS', 48),

        // How many pull requests the existing-fix check inspects per repo per
        // scan. Each one costs a file listing, so this bounds the scan's API
        // use; the most recently updated are checked first.
        'max_prs_inspected' => (int) env('YAK_CI_MAX_PRS_INSPECTED', 20),

        // How long scan decisions stay on the Observations page.
        'observation_retention_days' => (int) env('YAK_OBSERVATION_RETENTION_DAYS', 90),

        // Which CI jobs are worth reading logs from. A workflow run also
        // contains build, lint, deploy and notify jobs; their failures are
        // real breakage, not flaky tests, and their logs are large. A job
        // qualifies when its name contains one of these (case-insensitive).
        // Set YAK_CI_TEST_JOB_PATTERNS to a comma-separated list to override.
        'test_job_patterns' => array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) env(
                'YAK_CI_TEST_JOB_PATTERNS',
                'test,spec,pest,phpunit,jest,vitest,pytest,rspec',
            )),
        ))),

        // Checked after the list above and wins over it. Jobs that act *on* a
        // test run rather than running one — "Notify Slack (tests)", "Deploy
        // after tests" — otherwise match on the word alone.
        'test_job_exclude_patterns' => array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) env(
                'YAK_CI_TEST_JOB_EXCLUDE_PATTERNS',
                'notify,deploy,publish,release,announce,upload,audit',
            )),
        ))),
    ],

    // Jobs that fail on several branches for a shared cause. Yak correlates
    // the failures from workflow_job webhooks and opens a fix task.
    'ci_failure' => [
        // How far back failures on other branches count as the same cause.
        'correlation_window_hours' => (int) env('YAK_CI_FAILURE_CORRELATION_WINDOW_HOURS', 72),

        // How long a claim suppresses a new task for the same job.
        'claim_window_hours' => (int) env('YAK_CI_FAILURE_CLAIM_WINDOW_HOURS', 168),

        // Hours to wait before retrying a failed fix; the last value repeats.
        'retry_backoff_hours' => [24, 48, 168],

        // Branches whose failures are never counted (comma-separated).
        'ignored_branch_prefixes' => array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) env('YAK_CI_FAILURE_IGNORED_BRANCH_PREFIXES', 'yak/')),
        ))),

        // Jobs whose name contains one of these never count (case-insensitive).
        'job_exclude_patterns' => array_values(array_filter(array_map(
            trim(...),
            explode(',', (string) env(
                'YAK_CI_FAILURE_JOB_EXCLUDE_PATTERNS',
                'notify,deploy,publish,release,announce,upload',
            )),
        ))),

        // Lines of failing job log included in the task prompt.
        'log_excerpt_lines' => 120,
    ],

    /*
    |--------------------------------------------------------------------------
    | Channel Configuration
    |--------------------------------------------------------------------------
    */

    'channels' => [

        'slack' => [
            'driver' => 'slack',
            'bot_token' => env('YAK_SLACK_BOT_TOKEN'),
            'signing_secret' => env('YAK_SLACK_SIGNING_SECRET'),

            // Workspace URL (e.g. "https://acme.slack.com"). Used to build
            // deep links from the dashboard back to the original thread.
            'workspace_url' => env('YAK_SLACK_WORKSPACE_URL'),

            // Channel ID (e.g. "C0123ABCD") that receives health check alerts,
            // such as an expired Claude session. The bot must be a member.
            'alert_channel' => env('YAK_SLACK_ALERT_CHANNEL'),

            // Channel ID that receives preview repair posts: a repair pull
            // request opened, previews still failing, investigations paused.
            // The bot must be a member. Blank skips the posts.
            'feed_channel' => env('YAK_SLACK_FEED_CHANNEL', ''),
        ],

        'linear' => [
            'driver' => 'linear',
            // Sample tickets in place of linear.app, for a preview. Only a local app reads it.
            'demo' => (bool) env('YAK_LINEAR_DEMO', false),
            'webhook_secret' => env('YAK_LINEAR_WEBHOOK_SECRET'),
            'done_state_id' => env('YAK_LINEAR_DONE_STATE_ID'),
            'cancelled_state_id' => env('YAK_LINEAR_CANCELLED_STATE_ID'),
            'in_review_state_id' => env('YAK_LINEAR_IN_REVIEW_STATE_ID'),
            'started_state_id' => env('YAK_LINEAR_STARTED_STATE_ID'),

            // OAuth2 app credentials — used by the outbound driver to post
            // comments and update issue state as the Yak app.
            'oauth_client_id' => env('YAK_LINEAR_OAUTH_CLIENT_ID'),
            'oauth_client_secret' => env('YAK_LINEAR_OAUTH_CLIENT_SECRET'),
            'oauth_redirect_uri' => env('YAK_LINEAR_OAUTH_REDIRECT_URI'),
            'oauth_scopes' => env('YAK_LINEAR_OAUTH_SCOPES', 'read,write,app:assignable,app:mentionable'),
        ],

        'email' => [
            'driver' => 'email',

            // Postmark inbound webhooks carry no signature, so the webhook
            // URL configured in Postmark holds HTTP basic auth credentials:
            // https://yak:<password>@<host>/webhooks/email
            'webhook_password' => env('YAK_EMAIL_WEBHOOK_PASSWORD'),

            // The address people forward to, shown on the settings page.
            'inbound_address' => env('YAK_EMAIL_INBOUND_ADDRESS'),

            // Reply-To on acknowledgments, so a reply never reaches the
            // inbound address. Defaults to no-reply@ on the inbound domain.
            'reply_to' => env('YAK_EMAIL_REPLY_TO'),

            // Only accept mail with a valid DKIM signature from the From
            // domain. Turn off for local development only.
            'require_dkim' => (bool) env('YAK_EMAIL_REQUIRE_DKIM', true),

            // Attachments larger than this are skipped and logged.
            'max_attachment_bytes' => 25 * 1024 * 1024,
        ],

        'sentry' => [
            'driver' => 'sentry',
            'auth_token' => env('YAK_SENTRY_AUTH_TOKEN'),
            'webhook_secret' => env('YAK_SENTRY_WEBHOOK_SECRET'),
            'org_slug' => env('YAK_SENTRY_ORG_SLUG'),
            'region_url' => env('YAK_SENTRY_REGION_URL', 'https://us.sentry.io'),

            // Slug of the Sentry internal integration that receives the alert webhook. Yak creates its
            // alerts with this integration as the action. Without it, alert sync is off.
            'app_slug' => env('YAK_SENTRY_APP_SLUG') ?: null,

            // Optional extra opt-in: when set, an issue is only picked up if
            // its event carries a tag with this key. Off by default — the
            // alert rule you point at Yak is already the opt-in, and a tag
            // has to be set in application code at the moment the error is
            // thrown, which is the wrong place to decide this.
            'required_tag' => env('YAK_SENTRY_REQUIRED_TAG') ?: null,
        ],

        'drone' => [
            'driver' => 'drone',
            'url' => env('YAK_DRONE_URL'),
            'token' => env('YAK_DRONE_TOKEN'),
        ],

        'github' => [
            'driver' => 'github',
            'app_id' => env('YAK_GITHUB_APP_ID'),
            'private_key' => env('YAK_GITHUB_PRIVATE_KEY_PATH') && file_exists((string) env('YAK_GITHUB_PRIVATE_KEY_PATH'))
                ? file_get_contents((string) env('YAK_GITHUB_PRIVATE_KEY_PATH'))
                : env('YAK_GITHUB_PRIVATE_KEY', ''),
            'installation_id' => (int) env('YAK_GITHUB_INSTALLATION_ID'),
            'webhook_secret' => env('YAK_GITHUB_WEBHOOK_SECRET'),
            'app_bot_login' => env('GITHUB_APP_BOT_LOGIN') ?: 'yak-bot[bot]',
            'app_bot_login_override' => (string) env('GITHUB_APP_BOT_LOGIN', ''),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Channel Classes
    |--------------------------------------------------------------------------
    |
    | Fully-qualified class names of channel entry classes. Each must
    | implement App\Channels\Channel. Populated incrementally as each
    | channel is migrated into app/Channels/{Name}/. Until a channel
    | appears here, ChannelServiceProvider still uses the legacy
    | hardcoded controller map for that channel's webhook routes.
    |
    */

    'channel_classes' => [
        GitHubChannel::class,   // always-on
        DroneChannel::class,
        SentryChannel::class,
        LinearChannel::class,
        SlackChannel::class,
        EmailChannel::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Branch Deployments Configuration
    |--------------------------------------------------------------------------
    */

    'deployments' => [
        'hostname_suffix' => env('YAK_DEPLOYMENTS_HOSTNAME_SUFFIX', 'yak.example.com'),
        'running_cap' => (int) env('YAK_DEPLOYMENTS_RUNNING_CAP', 6),
        'idle_minutes' => (int) env('YAK_DEPLOYMENTS_IDLE_MINUTES', 15),
        'container_lock_wait_seconds' => (int) env('YAK_DEPLOYMENTS_CONTAINER_LOCK_WAIT_SECONDS', 15),
        'container_lock_budget_seconds' => (int) env('YAK_DEPLOYMENTS_CONTAINER_LOCK_BUDGET_SECONDS', 120),
        'destroy_days' => (int) env('YAK_DEPLOYMENTS_DESTROY_DAYS', 7),
        'long_lived_idle_minutes' => (int) env('YAK_DEPLOYMENTS_LONG_LIVED_IDLE_MINUTES', 4320), // 3 days
        'release_branch_prefix' => env('YAK_DEPLOYMENTS_RELEASE_BRANCH_PREFIX', 'release/'),
        'stuck_starting_minutes' => (int) env('YAK_DEPLOYMENTS_STUCK_STARTING_MINUTES', 30),
        'stuck_destroying_minutes' => (int) env('YAK_DEPLOYMENTS_STUCK_DESTROYING_MINUTES', 60),
        'eviction_grace_minutes' => (int) env('YAK_DEPLOYMENTS_EVICTION_GRACE_MINUTES', 5),
        'default_port' => (int) env('YAK_DEPLOYMENTS_DEFAULT_PORT', 80),
        'default_health_probe_path' => env('YAK_DEPLOYMENTS_DEFAULT_HEALTH_PROBE_PATH', '/'),
        'default_wake_timeout_seconds' => (int) env('YAK_DEPLOYMENTS_DEFAULT_WAKE_TIMEOUT_SECONDS', 120),
        'default_cold_start_timeout_seconds' => (int) env('YAK_DEPLOYMENTS_DEFAULT_COLD_START_TIMEOUT_SECONDS', 60),
        'default_checkout_refresh_timeout_seconds' => (int) env('YAK_DEPLOYMENTS_DEFAULT_CHECKOUT_REFRESH_TIMEOUT_SECONDS', 900),
        'default_health_probe_timeout_seconds' => (int) env('YAK_DEPLOYMENTS_DEFAULT_HEALTH_PROBE_TIMEOUT_SECONDS', 60),

        'internal' => [
            // CIDR range of the reverse-proxy (ingress) source. Yak's default install
            // runs Caddy on the host; requests to /internal/* arrive from loopback or
            // from the gateway of whichever Docker bridge publishes the app port.
            // Comma-separated list; the default is loopback plus Docker's private bridge range.
            'ingress_ip_cidr' => env('YAK_DEPLOYMENTS_INGRESS_IP_CIDR', '127.0.0.1/32,172.16.0.0/12'),
        ],

        'share' => [
            'default_days' => (int) env('YAK_DEPLOYMENTS_SHARE_DEFAULT_DAYS', 7),
            'max_days' => (int) env('YAK_DEPLOYMENTS_SHARE_MAX_DAYS', 30),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Running copies for reviewers
    |--------------------------------------------------------------------------
    |
    | Each person who reviews a pull request gets their own copy of the app. The
    | copies have their own places next to the previews and the thread sandboxes.
    |
    */

    'review_app' => [
        'running_cap' => (int) env('YAK_REVIEW_APP_RUNNING_CAP', 6),
        'per_person_cap' => (int) env('YAK_REVIEW_APP_PER_PERSON_CAP', 2),
        'idle_minutes' => (int) env('YAK_REVIEW_APP_IDLE_MINUTES', 15),
        // A copy that nobody opened for this long can give its place to another person.
        'grace_minutes' => (int) env('YAK_REVIEW_APP_GRACE_MINUTES', 3),
        'remove_hours' => (int) env('YAK_REVIEW_APP_REMOVE_HOURS', 24),
        'memory_mb' => (int) env('YAK_REVIEW_APP_MEMORY_MB', 4096),
        'web_workers' => (int) env('YAK_REVIEW_APP_WEB_WORKERS', 2),
        'case_timeout_seconds' => (int) env('YAK_REVIEW_APP_CASE_TIMEOUT_SECONDS', 180),
    ],

    /*
    |--------------------------------------------------------------------------
    | Follow-Up Configuration
    |--------------------------------------------------------------------------
    */

    'followup' => [
        'github_prefixes' => env('YAK_FOLLOWUP_GITHUB_PREFIXES', '/yak,@yak-bot[bot],yak:'),
        'github_batch_window_seconds' => (int) env('YAK_FOLLOWUP_GITHUB_BATCH_WINDOW_SECONDS', 60),
        'github_review_triage_enabled' => (bool) env('YAK_FOLLOWUP_GITHUB_REVIEW_TRIAGE', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | PR Review Configuration
    |--------------------------------------------------------------------------
    */

    /*
    |--------------------------------------------------------------------------
    | Co-owner gate
    |--------------------------------------------------------------------------
    |
    | `enforce` or `off`, for a repository whose `.yak/config.yml` does not say.
    | With `enforce`, a risky change asked for by somebody without write access
    | on GitHub waits for a person who has it before its pull request opens.
    |
    */
    'co_owner_gate' => [
        'default_mode' => 'enforce',
    ],

    'pr_review' => [
        // Largest classifier prompt (concerns plus diff), in characters.
        'classifier_max_diff_characters' => 200000,

        // Files that decide how Yak reviews and approves a repository. A diff
        // touching them always needs a human, whatever the repository says, so
        // a PR cannot loosen the policy it is judged by. The rest of .yak/
        // (setup.sh, preview.yml) is reviewed like ordinary code.
        'config_floor_paths' => [
            '.yak/config.yml', '.yak/risk-profile.yml', 'CODEOWNERS', '.github/CODEOWNERS', 'docs/CODEOWNERS', 'AGENTS.md', 'CLAUDE.md',
        ],

        // The hard floor: a diff touching any of these always needs a human.
        // Repository-agnostic and not repository editable.
        'approval_veto_paths' => [
            '.yak/config.yml', '.yak/risk-profile.yml', 'AGENTS.md', 'CLAUDE.md', 'CODEOWNERS', '.github/CODEOWNERS', 'docs/CODEOWNERS',
            '.claude/**', '.github/**', '.drone*', '.gitlab-ci.yml', '.circleci/**', 'Jenkinsfile',
            'Dockerfile*', '**/Dockerfile*', 'docker/**', 'docker-compose*', 'compose.yml', 'compose.yaml',
            '.dockerignore', 'ansible/**', '*.tf', '*.tfvars', 'Procfile',
            'database/migrations/**', 'migrations/**', '**/migrations/**', 'db/migrate/**',
            '.env*', '*.pem', '*.key', 'auth.json',
            'config/auth.php', 'config/sanctum.php', 'config/fortify.php',
        ],
        // What counts as a test file for the approval gate. Not repository
        // editable: widening this makes approval easier, so it stays with the
        // host. Covers the layouts Yak's supported repositories actually use.
        'approval_test_paths' => [
            'tests/**', 'test/**', 'spec/**',
            '__tests__/**', '**/__tests__/**', 'testdata/**', '**/testdata/**',
            '*Test.php', '*Spec.php', '*_test.go', '*_test.py', 'test_*.py', '*_spec.rb',
            '*.test.js', '*.test.jsx', '*.test.ts', '*.test.tsx',
            '*.spec.js', '*.spec.jsx', '*.spec.ts', '*.spec.tsx',
        ],
        'reaction_poll_window_days' => (int) env('YAK_PR_REVIEW_POLL_DAYS', 30),
        'max_findings_per_review' => (int) env('YAK_PR_REVIEW_MAX_FINDINGS', 10),
        // How many earlier findings a follow-up review judges; past it the oldest wait for a later one.
        'max_prior_findings' => 60,
        'enabled_globally' => (bool) env('YAK_PR_REVIEW_ENABLED_GLOBALLY', true),
        // Review PRs that Yak opened itself, the same way it reviews human PRs.
        'self_review_enabled' => (bool) env('YAK_PR_SELF_REVIEW_ENABLED', true),
        'default_path_excludes' => [
            'vendor/**', 'node_modules/**', 'public/build/**', 'public/hot',
            'storage/**', '*.min.js', '*.min.css',
            '.idea/**', '.vscode/**',
        ],

        // The deep review pass: a lead agent and specialists, switched on per
        // repository with `review.deep.enabled`. A specialist with `paths` runs
        // only when the diff touches a matching path; `always` ones run on every
        // deep review. `YAK_PR_REVIEW_DEEP_MODEL_<NAME>` overrides a model. `runs` is how
        // often a specialist runs in every deep review (default 1); `repeat_on_critical`
        // raises that to `repeat_runs` on a critical change.
        'deep' => [
            // Changed lines of code at which a change counts as large. Paths that match
            // `large_change_ignore` (tests, docs, lock files, fixtures, generated files) are not counted.
            'large_change_lines' => (int) env('YAK_PR_REVIEW_DEEP_LARGE_CHANGE_LINES', 1000),
            'large_change_ignore' => [
                'tests/**', '**/tests/**', 'test/**', '**/test/**', '**/__tests__/**', 'spec/**', '**/spec/**',
                '**/fixtures/**', '**/__snapshots__/**', '*.test.*', '*.spec.*', '*_test.go', '*Test.php',
                '*.md', 'docs/**', 'changelog/**', '*.lock', 'package-lock.json', 'pnpm-lock.yaml', 'go.sum', '*.snap', '*.svg',
                'resources/js/routes/**', 'resources/js/actions/**',
            ],
            // A deep review waits for the 5-hour window to reset when the account's last reading is at or above this share.
            'max_account_usage' => (float) env('YAK_PR_REVIEW_DEEP_MAX_ACCOUNT_USAGE', 0.8),
            'lead_model' => env('YAK_PR_REVIEW_DEEP_LEAD_MODEL', 'opus'),
            'repeat_runs' => (int) env('YAK_PR_REVIEW_DEEP_REPEAT_RUNS', 3),
            'specialist_max_turns' => 100,
            // A specialist whose files hold more than one part runs once per part and reads that part in full.
            'part_lines' => 2500,
            'part_files' => 40,
            'max_parts' => 6,
            // The deep review posts at most this many nits (`consider` findings).
            'max_nits' => (int) env('YAK_PR_REVIEW_DEEP_MAX_NITS', 3),
            'specialists' => [
                'logic' => ['model' => env('YAK_PR_REVIEW_DEEP_MODEL_LOGIC', 'fable'), 'always' => true, 'runs' => (int) env('YAK_PR_REVIEW_DEEP_LOGIC_RUNS', 2), 'repeat_on_critical' => true],
                'security' => ['model' => env('YAK_PR_REVIEW_DEEP_MODEL_SECURITY', 'opus'), 'always' => true, 'repeat_on_critical' => true],
                'tests' => ['model' => env('YAK_PR_REVIEW_DEEP_MODEL_TESTS', 'sonnet'), 'always' => true],
                'conventions' => ['model' => env('YAK_PR_REVIEW_DEEP_MODEL_CONVENTIONS', 'sonnet'), 'always' => true],
                'data' => [
                    'model' => env('YAK_PR_REVIEW_DEEP_MODEL_DATA', 'opus'),
                    'optional_when' => 'the diff touches what this specialist covers even though no path matched.',
                    'paths' => [
                        'database/migrations/**', 'migrations/**', '**/migrations/**', 'db/migrate/**',
                        'database/seeders/**', 'app/Models/**', '*.sql', 'prisma/schema.prisma',
                    ],
                ],
                'deployment' => [
                    'model' => env('YAK_PR_REVIEW_DEEP_MODEL_DEPLOYMENT', 'opus'),
                    'optional_when' => 'the diff touches what this specialist covers even though no path matched.',
                    'paths' => [
                        'config/**', '.env*', 'Dockerfile*', '**/Dockerfile*', 'docker/**', 'docker-compose*',
                        'compose.y*ml', '.github/**', '.gitlab-ci.yml', 'ansible/**', '*.tf', 'Procfile',
                        'app/Jobs/**', 'app/Console/**', 'routes/console.php',
                        'composer.json', 'composer.lock', 'package.json', 'package-lock.json', 'go.mod', 'requirements*.txt',
                    ],
                ],
                'compatibility' => [
                    'model' => env('YAK_PR_REVIEW_DEEP_MODEL_COMPATIBILITY', 'opus'),
                    'optional_when' => 'the diff touches what this specialist covers even though no path matched.',
                    'paths' => [
                        'routes/**', 'app/Http/Resources/**', 'app/Events/**', 'app/Http/Controllers/Api/**',
                        'openapi*', '**/*.proto', 'schemas/**',
                    ],
                ],
                'performance' => [
                    'model' => env('YAK_PR_REVIEW_DEEP_MODEL_PERFORMANCE', 'opus'),
                    'optional_when' => 'the diff touches database queries, loops over collections, request handlers, or calls to other services.',
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Telemetry
    |--------------------------------------------------------------------------
    |
    | Local-only metrics about how Yak is used and how it performs: one row
    | per agent run (task_runs) and an append-only event stream
    | (telemetry_events). Nothing leaves this instance; the Analytics page
    | reads straight from these tables. Set YAK_TELEMETRY_ENABLED=false to
    | opt out entirely -- every emitter becomes a no-op and the Analytics
    | page explains that collection is off.
    |
    */

    'telemetry' => [
        'enabled' => (bool) env('YAK_TELEMETRY_ENABLED', true),

        // Raw telemetry_events rows older than this are pruned daily.
        // task_runs rows are kept indefinitely (one small row per run).
        'retention_days' => (int) env('YAK_TELEMETRY_RETENTION_DAYS', 90),

        // Poll GitHub hourly for the state of Yak-opened PRs that have not
        // been reported merged or closed, so a missed webhook cannot leave
        // a PR looking open forever. Also counts human commits on the PR.
        'reconcile_pr_state' => (bool) env('YAK_TELEMETRY_RECONCILE_PR_STATE', true),
    ],

    'ssh' => [
        'github_ttl_seconds' => (int) env('YAK_SSH_GITHUB_TTL_SECONDS', 300),
        'github_negative_ttl_seconds' => (int) env('YAK_SSH_GITHUB_NEGATIVE_TTL_SECONDS', 900),
        'github_stale_days' => (int) env('YAK_SSH_GITHUB_STALE_DAYS', 7),
        'jump_host' => env('YAK_SSH_JUMP_HOST'),
        'jump_port' => (int) env('YAK_SSH_JUMP_PORT', 2222),
        'jump_host_key_fingerprints' => array_values(array_filter(array_map('trim', explode(',', (string) env('YAK_SSH_JUMP_HOST_KEY_FINGERPRINTS', ''))))),
        'jump_user' => env('YAK_SSH_JUMP_USER', 'yak-jump'),
        'internal_token' => env('YAK_SSH_INTERNAL_TOKEN'),
        'terminal_ws_url' => env('YAK_SSH_TERMINAL_WS_URL'),
        'terminal_allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('YAK_SSH_TERMINAL_ALLOWED_ORIGINS', ''))))),
        'terminal_token_ttl' => (int) env('YAK_SSH_TERMINAL_TOKEN_TTL', 60),
        'terminal_key_ttl' => (int) env('YAK_SSH_TERMINAL_KEY_TTL', 900),
        'wake_wait_timeout' => (int) env('YAK_SSH_WAKE_WAIT_TIMEOUT', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Thread files
    |--------------------------------------------------------------------------
    |
    | File browser and editor limits: largest file opened for editing, and the
    | most entries listed for one folder.
    |
    */

    'files' => [
        'max_edit_bytes' => (int) env('YAK_FILES_MAX_EDIT_BYTES', 1_000_000),
        'max_image_bytes' => (int) env('YAK_FILES_MAX_IMAGE_BYTES', 10_000_000),
        'tree_limit' => (int) env('YAK_FILES_TREE_LIMIT', 2000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Threads
    |--------------------------------------------------------------------------
    |
    | Thread sandbox lifecycle, turn guards, stacks and the session store.
    |
    */

    'threads' => [
        // Notes on the running app in the Preview tab. Set by the Ansible variable yak_thread_app_notes.
        'app_notes' => (bool) env('YAK_THREADS_APP_NOTES', false),
        'artifact_pull_max_bytes' => (int) env('YAK_THREADS_ARTIFACT_PULL_MAX_BYTES', 256 * 1024 * 1024),
        'auth_proxy_validation_address' => env('YAK_THREADS_AUTH_PROXY_VALIDATION_ADDRESS'),
        'usage_limit_fallback_minutes' => (int) env('YAK_THREADS_USAGE_LIMIT_FALLBACK_MINUTES', 60),
        'turn_grace_seconds' => (int) env('YAK_THREADS_TURN_GRACE_SECONDS', 30),
        // How long a settled turn waits before it hands over to a request that is waiting behind it.
        'waiting_request_grace_seconds' => (int) env('YAK_THREADS_WAITING_REQUEST_GRACE_SECONDS', 2),
        'session_activity_seconds' => (int) env('YAK_THREAD_SESSION_ACTIVITY_SECONDS', 120),
        'turn_wall_clock_minutes' => (int) env('YAK_THREADS_TURN_WALL_CLOCK_MINUTES', 240),
        'pause_to_stop_minutes' => (int) env('YAK_THREADS_PAUSE_TO_STOP_MINUTES', 30),
        'stop_to_destroy_hours' => (int) env('YAK_THREADS_STOP_TO_DESTROY_HOURS', 72),
        'max_destroy_after_hours' => (int) env('YAK_THREADS_MAX_DESTROY_AFTER_HOURS', 168),
        'session_retention_days' => (int) env('YAK_THREADS_SESSION_RETENTION_DAYS', 30),
        // Days a copy of an image that a tool returned to Claude is kept, whether its thread is open or closed.
        'step_image_retention_days' => (int) env('YAK_THREADS_STEP_IMAGE_RETENTION_DAYS', 14),
        'stream_catchup_minutes' => (int) env('YAK_THREADS_STREAM_CATCHUP_MINUTES', 10),
        'awake_cap' => (int) env('YAK_THREADS_AWAKE_CAP', 8),
        // Most places that automation work may hold awake at once; kept below the global cap so people always have one.
        'awake_cap_automation' => (int) env('YAK_THREADS_AWAKE_CAP_AUTOMATION', 3),
        'person_awake_cap' => (int) env('YAK_THREADS_PERSON_AWAKE_CAP', 4),
        'memory_floor_gb' => (int) env('YAK_THREADS_MEMORY_FLOOR_GB', 8),
        'pool_watermark_percent' => (int) env('YAK_THREADS_POOL_WATERMARK_PERCENT', 80),
        'eviction_grace_minutes' => (int) env('YAK_THREADS_EVICTION_GRACE_MINUTES', 10),
        'stop_timeout_seconds' => (int) env('YAK_THREADS_STOP_TIMEOUT_SECONDS', 60),
        'wake_pause_grace_minutes' => (int) env('YAK_THREADS_WAKE_PAUSE_GRACE_MINUTES', 5),
        'max_children' => (int) env('YAK_THREADS_MAX_CHILDREN', 12),
        // 0 means as many sub-threads as fit; a number is a ceiling for one main thread.
        'child_awake_limit' => (int) env('YAK_THREADS_CHILD_AWAKE_LIMIT', 0),
        // How often a sub-thread starts again by itself after a failure that another try can fix.
        'failure_retries' => (int) env('YAK_THREADS_FAILURE_RETRIES', 2),
        'child_result_wait_minutes' => (int) env('YAK_THREADS_CHILD_RESULT_WAIT_MINUTES', 10),
        'pair_message_throttle_per_minute' => (int) env('YAK_THREADS_PAIR_MESSAGE_THROTTLE_PER_MINUTE', 6),
        'stack_alert_turns' => (int) env('YAK_THREADS_STACK_ALERT_TURNS', 50),
        'stack_alert_children' => (int) env('YAK_THREADS_STACK_ALERT_CHILDREN', 12),
        // Stream Claude's reply text, thinking and tool input into the thread as it is written. Off sends whole blocks.
        'stream_replies' => (bool) env('YAK_THREADS_STREAM_REPLIES', true),
        // Claude's own subagents: background agents and workflows, per-agent stop, agent events. Off restores the old runner behaviour.
        'subagents' => (bool) env('YAK_THREADS_SUBAGENTS', true),
        // Undocumented SDK option that forwards depth-2 agent tool calls; turn it off if a CLI update removes it.
        'subagents_forward_nested' => (bool) env('YAK_THREADS_SUBAGENTS_FORWARD_NESTED', true),
        // Claude's AskUserQuestion tool: the turn waits for the person's answer. Off restores the text-fence questions.
        'ask_user_question' => (bool) env('YAK_THREADS_ASK_USER_QUESTION', true),
        // After a turn, a small model checks whether the reply ends in a question to a person and turns it into a question card.
        'find_open_questions' => (bool) env('YAK_THREADS_FIND_OPEN_QUESTIONS', true),
        // How long a live question holds the turn open before Claude is told to stop and wait for a reply.
        'question_wait_minutes' => (int) env('YAK_THREADS_QUESTION_WAIT_MINUTES', 30),
        'runner_restart_cap' => (int) env('YAK_THREADS_RUNNER_RESTART_CAP', 3),
        // A runner that has not said started this long after its start is treated as lost and restarted.
        'runner_start_timeout_seconds' => (int) env('YAK_THREADS_RUNNER_START_TIMEOUT_SECONDS', 60),
        'diff_max_bytes' => (int) env('YAK_THREADS_DIFF_MAX_BYTES', 1048576),

        'session_store_path' => env('YAK_THREADS_SESSION_STORE_PATH', storage_path('app/session-store')),

        // Base64 encoded 32 byte libsodium secretbox key. Never stored in the database.
        'session_store_key' => env('YAK_SESSION_STORE_KEY'),

        'credential_socket' => env('YAK_THREADS_CREDENTIAL_SOCKET', '/run/yak/credentials.sock'),

        // Uid of the broker system user, the only peer allowed on the credential socket.
        'credential_socket_uid' => env('YAK_THREADS_CREDENTIAL_SOCKET_UID') === null ? null : (int) env('YAK_THREADS_CREDENTIAL_SOCKET_UID'),
        'credential_socket_directory_gid' => env('YAK_THREADS_CREDENTIAL_SOCKET_DIRECTORY_GID') === null ? null : (int) env('YAK_THREADS_CREDENTIAL_SOCKET_DIRECTORY_GID'),

        // Cache store holding placeholder bindings (sha256 only). Keep it off Redis.
        'placeholder_store' => env('YAK_THREADS_PLACEHOLDER_STORE', 'database'),

        // Address of the auth proxy on the Incus bridge (10.100.0.1, see the incus Ansible role).
        'auth_proxy_url' => env('YAK_THREADS_AUTH_PROXY_URL', 'http://10.100.0.1:8787'),

        'preview_activity_minutes' => (int) env('YAK_THREADS_PREVIEW_ACTIVITY_MINUTES', 5),

        // Desktop Safari blocks the cross-site preview iframe cookie handshake; the panel shows an open-in-new-tab card instead.
        'preview_safari_fallback' => (bool) env('YAK_THREADS_PREVIEW_SAFARI_FALLBACK', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Web push
    |--------------------------------------------------------------------------
    |
    | VAPID keys live in config/webpush.php. ios_supported hides the iOS
    | install steps on the settings page when push is not offered there.
    |
    */

    'push' => [
        'ios_supported' => (bool) env('YAK_PUSH_IOS_SUPPORTED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections
    |--------------------------------------------------------------------------
    |
    | Tool servers that the agent in a thread may call. A connection must use
    | https and a public address; private_hosts lists the exceptions.
    |
    */

    'connections' => [
        // Comma separated host names that may resolve to private addresses.
        'private_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('YAK_CONNECTIONS_PRIVATE_HOSTS', ''))))),
        'call_timeout_seconds' => (int) env('YAK_CONNECTIONS_CALL_TIMEOUT_SECONDS', 25),
        // A call that nobody answered after this long gets an error sentence.
        'call_wait_seconds' => (int) env('YAK_CONNECTIONS_CALL_WAIT_SECONDS', 90),
        'max_text_bytes' => (int) env('YAK_CONNECTIONS_MAX_TEXT_BYTES', 64 * 1024),
        'calls_per_minute' => (int) env('YAK_CONNECTIONS_CALLS_PER_MINUTE', 60),
        'log_input_max_characters' => (int) env('YAK_CONNECTIONS_LOG_INPUT_MAX_CHARACTERS', 2000),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ask Yak
    |--------------------------------------------------------------------------
    |
    | One private conversation per person. Claude runs in a small shared
    | container without tools of its own; the person's sandbox of a repository
    | starts only when a question needs code.
    |
    */

    'ask' => [
        // A family alias, resolved to the newest model of that family when a session starts.
        'model' => env('YAK_ASK_MODEL', 'sonnet'),
        'keep_days' => 7,
        // Sandboxes of this conversation, all people. They have their own places next to the threads.
        'places' => (int) env('YAK_ASK_PLACES', 4),
        // Conversations with a running Claude, all people. They share the memory of the room, at about 300 MB each.
        'sessions' => (int) env('YAK_ASK_SESSIONS', 6),
        'sandbox_memory' => env('YAK_ASK_SANDBOX_MEMORY', '2GB'),
        'room_memory' => env('YAK_ASK_ROOM_MEMORY', '2GB'),
    ],

    'e2e' => [
        'enabled' => (bool) env('YAK_E2E', false),
    ],

    'changelog' => [
        'path' => env('YAK_CHANGELOG_PATH', base_path('changelog')),
        'images_path' => public_path('images/changelog'),
    ],

];
