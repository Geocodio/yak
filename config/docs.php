<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Documentation site base URL
    |--------------------------------------------------------------------------
    |
    | Yak's user-facing documentation is rendered from `docs/` via the Astro
    | Starlight site in `docs-site/` and deployed to GitHub Pages. The app
    | links into it from empty states, health rows, tooltips, etc.
    |
    | URL pattern: {base_url}{anchor_path}. The Starlight site is configured
    | with `trailingSlash: 'always'`, so all paths end with '/'.
    |
    */

    'base_url' => rtrim((string) env('YAK_DOCS_URL', 'https://geocodio.github.io/yak/docs/'), '/') . '/',

    /*
    |--------------------------------------------------------------------------
    | Anchor map
    |--------------------------------------------------------------------------
    |
    | Short keys that resolve to paths (relative to base_url). Used by the
    | `<x-doc-link>` Blade component and the `docs_url()` helper. Organize
    | alphabetically within each doc file. Verify anchor slugs match
    | Starlight's kebab-case slug of the heading text.
    |
    */

    'anchors' => [
        // Root
        'home' => '',

        // Setup
        'setup' => 'setup/',
        'setup.slack' => 'setup/#slack-optional',
        'setup.linear' => 'setup/#linear-optional',
        'setup.sentry' => 'setup/#sentry-optional',
        'setup.drone' => 'setup/#drone-ci-optional',
        'setup.updating' => 'setup/#updating-yak',

        // Channels
        'channels' => 'channels/',
        'channels.github' => 'channels/#github-required',
        'channels.slack' => 'channels/#slack-optional',
        'channels.linear' => 'channels/#linear-optional',
        'channels.sentry' => 'channels/#sentry-optional',
        'channels.email' => 'channels/#email-optional',
        'channels.drone' => 'channels/#drone-ci-optional',
        'channels.manual' => 'channels/#the-yakrun-command-always-available',
        'channels.adding' => 'channels/#adding-a-new-channel',

        // Repositories
        'repositories' => 'repositories/',
        'repositories.adding' => 'repositories/#adding-a-repository',
        'repositories.setup' => 'repositories/#the-setup-task',
        'repositories.config' => 'repo-config/',
        'repositories.claude-md' => 'repositories/#claudemd-the-highest-leverage-config-point',
        'repositories.management' => 'repositories/#repo-management-pages',
        'repositories.multi-repo' => 'repositories/#multi-repo-requests',
        'repositories.pr-review' => 'repositories/#pr-review-toggle',
        'repositories.refresh' => 'repositories/#repo-refresh',
        'repositories.rerun-setup' => 'repositories/#re-running-setup',
        'repositories.routing' => 'repositories/#routing-tasks-to-repos',

        // Public repos
        'public-repos' => 'public-repos/',

        // Previews
        'previews' => 'previews/',

        // Servers
        'servers.add' => 'setup/#add-a-sandbox-server',
        'servers.telemetry' => 'dashboard/#system',
        'servers.trouble' => 'troubleshooting/#a-sandbox-server-does-not-work',

        // Teleport
        'teleport' => 'teleport/',
        'teleport.install' => 'teleport/#install',
        'teleport.sign-in' => 'teleport/#sign-in',
        'teleport.first-teleport' => 'teleport/#first-teleport',

        // SSH and terminal
        'ssh' => 'ssh/',

        // Keys
        'keys' => 'keys/',

        // Claude accounts
        'accounts' => 'claude-accounts/',

        // PR review
        'pr-review' => 'pr-review/',

        // Architecture
        'architecture' => 'architecture/',
        'architecture.core-loop' => 'architecture/#the-life-of-a-turn',
        'architecture.state-machine' => 'architecture/#the-task-state-machine',
        'architecture.sandbox' => 'architecture/#sandboxes',
        'architecture.jobs' => 'operations/#queues-and-workers',

        // Prompting
        'prompting' => 'prompting/',
        'prompting.templates' => 'prompting/#task-prompt-templates',
        'prompting.mcp' => 'prompting/#mcp-servers',
        'connections' => 'connections/',

        // Datasets
        'datasets' => 'datasets/',
        'datasets.set-up' => 'datasets/#set-up-a-dataset',
        'datasets.approve' => 'datasets/#approve-a-dataset',
        'datasets.failed' => 'datasets/#when-a-download-fails',
        'datasets.logins' => 'datasets/#logins',
        'datasets.status' => 'datasets/#what-each-status-means',

        // Troubleshooting
        'troubleshooting' => 'troubleshooting/',
        'troubleshooting.stuck' => 'troubleshooting/#a-task-is-stuck-in-running',
        'troubleshooting.setup' => 'troubleshooting/#setup-task-fails-for-a-repo',
        'troubleshooting.webhooks' => 'troubleshooting/#webhooks-not-arriving',
        'troubleshooting.cli' => 'troubleshooting/#claude-errors',
        'troubleshooting.ci' => 'troubleshooting/#ci-integration-issues',
        'troubleshooting.costs' => 'troubleshooting/#high-costs',

        // Development
        'development' => 'development/',
    ],

];
