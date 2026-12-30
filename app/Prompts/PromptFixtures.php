<?php

namespace App\Prompts;

/**
 * Sample fixture data used by the prompt editor's live preview pane.
 *
 * Each prompt slug maps to a list of named variants. A variant has a `label`
 * (shown in the "Change sample" dropdown) and a `data` array (matching the
 * prompt's variables as declared in PromptDefinitions).
 *
 * @phpstan-type Fixture array{label: string, data: array<string, mixed>}
 */
class PromptFixtures
{
    /**
     * @return array<string, array<int, Fixture>>
     */
    public static function all(): array
    {
        return [
            'tasks-tune-pr-reviews' => [
                [
                    'label' => 'Four weeks of feedback',
                    'data' => [
                        'inputPath' => '/home/yak/review-tuning/input.json',
                        'weeks' => 4,
                        'promptSlugs' => [['slug' => 'tasks-review', 'label' => 'Pull request check'], ['slug' => 'tasks-review-deep', 'label' => 'Deep check']],
                        'specialists' => ['logic', 'security', 'tests'],
                    ],
                ],
            ],
            'system' => [
                [
                    'label' => 'Standard Sentry task',
                    'data' => [
                        'isThread' => true,
                        'taskId' => 'YAK-1234',
                        'devEnvironmentInstructions' => 'Run `docker compose up -d` to start services.',
                        'channelRules' => '',
                        'repoInstructions' => '',
                    ],
                ],
                [
                    'label' => 'With Sentry channel rules',
                    'data' => [
                        'isThread' => true,
                        'taskId' => 'YAK-5678',
                        'devEnvironmentInstructions' => 'Use PHP 8.3 and Node 22.',
                        'channelRules' => "## Sentry\nPost a comment to the Sentry issue when you finish.",
                        'repoInstructions' => '',
                    ],
                ],
                [
                    'label' => 'With repo-specific notes',
                    'data' => [
                        'isThread' => true,
                        'taskId' => 'YAK-9012',
                        'devEnvironmentInstructions' => 'Use PHP 8.3 and Node 22.',
                        'channelRules' => '',
                        'repoInstructions' => "- Skip running the full test suite locally — CI covers it (needs 800GB of fixture data).\n- Use pnpm, not npm.",
                    ],
                ],
                [
                    'label' => 'Sub-thread with its own pull request',
                    'data' => [
                        'isThread' => true,
                        'isSubThread' => true,
                        'opensPullRequest' => true,
                        'taskId' => 'YAK-3456',
                        'devEnvironmentInstructions' => 'Use PHP 8.3 and Node 22.',
                        'channelRules' => '',
                        'repoInstructions' => '',
                    ],
                ],
                [
                    'label' => 'Check or setup run',
                    'data' => [
                        'taskId' => 'YAK-7890',
                        'devEnvironmentInstructions' => 'Use PHP 8.3 and Node 22.',
                        'channelRules' => '',
                        'repoInstructions' => '',
                    ],
                ],
            ],
            'personality' => [
                [
                    'label' => 'Acknowledgment',
                    'data' => [
                        'type' => 'acknowledgment',
                        'context' => 'New task: fix a failing payment webhook in acme/billing.',
                    ],
                ],
                [
                    'label' => 'Result with PR link',
                    'data' => [
                        'type' => 'result',
                        'context' => 'Fixed a race condition in the CheckoutController. PR: https://github.com/acme/billing/pull/412',
                    ],
                ],
                [
                    'label' => 'Clarification',
                    'data' => [
                        'type' => 'clarification',
                        'context' => "I need to pick between two approaches:\n1. Cache the response for 60 seconds\n2. Use a database lock to prevent duplicates",
                    ],
                ],
            ],
            'tasks-sentry-fix' => [
                [
                    'label' => 'TypeError in controller',
                    'data' => [
                        'error' => 'TypeError: App\\Http\\Controllers\\BillingController::chargeCustomer(): Argument #1 ($customer) must be of type App\\Models\\Customer, null given',
                        'culprit' => 'App\\Http\\Controllers\\BillingController::chargeCustomer',
                        'stacktrace' => "app/Http/Controllers/BillingController.php:42\napp/Http/Kernel.php:127\npublic/index.php:51",
                        'context' => 'Occurs when a guest user hits the checkout page.',
                        'instructions' => 'Investigate the root cause and fix the error.',
                    ],
                ],
                [
                    'label' => 'N+1 query warning',
                    'data' => [
                        'error' => 'QueryException: too many queries (138) detected on /orders',
                        'culprit' => 'App\\Http\\Controllers\\OrderController::index',
                        'stacktrace' => 'app/Http/Controllers/OrderController.php:23',
                        'context' => '',
                        'instructions' => 'Eager-load the missing relationships.',
                    ],
                ],
            ],
            'tasks-linear-fix' => [
                [
                    'label' => 'Standard issue',
                    'data' => [
                        'title' => 'Add CSV export to the reports page',
                        'description' => "Users want to download their report data as CSV.\n\n- Keep the existing JSON API\n- Add a `?format=csv` query param\n- Stream the response to avoid OOM on large exports",
                        'identifier' => 'ACME-312',
                        'url' => 'https://linear.app/acme/issue/ACME-312',
                        'instructions' => 'Investigate and fix the issue.',
                    ],
                ],
                [
                    'label' => 'Bug with no description',
                    'data' => [
                        'title' => 'Fix 500 on the login page in Safari',
                        'description' => '',
                        'identifier' => 'ACME-421',
                        'url' => 'https://linear.app/acme/issue/ACME-421',
                        'instructions' => 'Reproduce, fix, and add a regression test.',
                    ],
                ],
            ],
            'tasks-slack-fix' => [
                [
                    'label' => 'Quick bug report',
                    'data' => [
                        'description' => 'The rate-limit middleware is rejecting legitimate requests from our mobile app after a 10k-req burst. Can you raise the limit and add an allowlist for the mobile client?',
                        'requesterName' => 'Alex',
                    ],
                ],
                [
                    'label' => 'Feature request',
                    'data' => [
                        'description' => 'Hey, can we add a dark-mode toggle to the settings page?',
                        'requesterName' => 'Priya',
                    ],
                ],
            ],
            'tasks-flaky-test' => [
                [
                    'label' => 'Database seeding race',
                    'data' => [
                        'tests' => [
                            [
                                'test_name' => 'Tests\\Feature\\CheckoutTest > user can complete checkout',
                                'test_class' => 'Tests\\Feature\\CheckoutTest',
                                'failure_output' => "Failed asserting that 2 matches expected 1.\n--- Expected\n+++ Actual\n-1\n+2",
                                'failure_count' => 3,
                                'build_urls' => ['https://ci.acme.com/builds/12345'],
                            ],
                        ],
                        'commitSha' => '9f2c1ab4d5e6f708192a3b4c5d6e7f8091a2b3c4',
                    ],
                ],
            ],
            'tasks-ci-failure' => [
                [
                    'label' => 'Vulnerable dependency on two branches',
                    'data' => [
                        'jobName' => 'audit',
                        'workflowName' => 'CI',
                        'workflowPath' => '.github/workflows/ci.yml',
                        'failures' => [
                            [
                                'branch' => 'main',
                                'head_sha' => '9f2c1ab4d5e6f708192a3b4c5d6e7f8091a2b3c4',
                                'job_url' => 'https://github.com/acme/site/actions/runs/1/job/10',
                                'failed_step' => 'composer audit',
                                'log_excerpt' => 'Found 1 security vulnerability advisory affecting 1 package: acme/lib (GHSA-abcd-efgh-jkmn-pqrs)',
                            ],
                            [
                                'branch' => 'feature/pricing',
                                'head_sha' => '4cd838f1e9e414d09ac1452aefabcc86d5cce58c',
                                'job_url' => 'https://github.com/acme/site/actions/runs/2/job/20',
                                'failed_step' => 'composer audit',
                                'log_excerpt' => 'Found 1 security vulnerability advisory affecting 1 package: acme/lib (GHSA-abcd-efgh-jkmn-pqrs)',
                            ],
                        ],
                        'defaultBranchLastGreenAt' => '2026-11-10T09:30:00+00:00',
                        'testNames' => [],
                        'advisoryIds' => ['GHSA-abcd-efgh-jkmn-pqrs'],
                        'openPullRequests' => [],
                    ],
                ],
            ],
            'tasks-preview-repair' => [
                [
                    'label' => 'Recipe builds a removed Dockerfile',
                    'data' => [
                        'branchName' => 'update-contact-page-design',
                        'pullRequestNumber' => 92,
                        'headSha' => '4cd838f1e9e414d09ac1452aefabcc86d5cce58c',
                        'phase' => 'refresh',
                        'failingCommand' => '$ cd /workspace && docker build -t acme/site:main . && docker compose up -d --force-recreate web',
                        'errorExcerpt' => "#1 [internal] load build definition from Dockerfile\nERROR: failed to build: failed to solve: failed to read dockerfile: open Dockerfile: no such file or directory",
                        'manifest' => [
                            'port' => 8090,
                            'health_probe_path' => '/up',
                            'cold_start' => 'cd /workspace && docker compose up -d',
                            'checkout_refresh' => 'cd /workspace && docker build -t acme/site:main . && docker compose up -d --force-recreate web',
                        ],
                    ],
                ],
            ],
            'tasks-setup' => [
                [
                    'label' => 'Laravel project',
                    'data' => [
                        'repoName' => 'acme/billing',
                        'currentManifest' => null,
                    ],
                ],
                [
                    'label' => 'Re-run with an existing manifest',
                    'data' => [
                        'repoName' => 'acme/billing',
                        'currentManifest' => json_encode([
                            'port' => 8080,
                            'health_probe_path' => '/up',
                            'cold_start' => 'cd /workspace && docker compose up -d',
                            'checkout_refresh' => "cd /workspace && sed -i 's|^APP_ENV=.*|APP_ENV=preview|' .env && docker compose up -d --force-recreate web",
                        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
                    ],
                ],
            ],
            'tasks-research' => [
                [
                    'label' => 'Architecture question',
                    'data' => [
                        'description' => 'Compare queue drivers for our workload — we process ~50k jobs/day, most under 1s, with a small tail of 30-second video processing jobs. Should we stay on Redis or switch to SQS?',
                    ],
                ],
            ],
            'tasks-retry' => [
                [
                    'label' => 'Failed test output',
                    'data' => [
                        'taskDescription' => 'Add a customer_id column to the orders table and backfill it from the linked customer record.',
                        'previousSummary' => 'Added the customer_id column via migration and updated the checkout controller to set it on order creation.',
                        'failureOutput' => "FAIL  Tests\\Feature\\CheckoutTest > user can complete checkout\n\nExpected 200 but got 500.\n\nSQLSTATE[42S22]: Column not found: 'customer_id'",
                    ],
                ],
            ],
            'tasks-clarification-answers' => [
                [
                    'label' => 'Two answers and a skip',
                    'data' => [
                        'taskDescription' => 'Add a credit exhaustion email',
                        'answers' => [
                            ['question' => 'Fire only on rejection?', 'answer' => 'Only on rejection', 'other' => null],
                            ['question' => 'Who receives it?', 'answer' => 'Every team member', 'other' => 'Owners first'],
                            ['question' => 'Demo accounts?', 'answer' => 'No answer. Use your judgment and say what you assumed.', 'other' => null],
                        ],
                        'note' => null,
                        'answeredBy' => 'Dana',
                        'isLastRound' => false,
                    ],
                ],
            ],
            'tasks-research-follow-up' => [
                [
                    'label' => 'Question with a previous report',
                    'data' => [
                        'question' => 'Which of these retry strategies would be cheapest to roll out first?',
                        'previousSummary' => 'Three retry strategies fit the geocode client: fixed delay, exponential backoff, and a circuit breaker.',
                        'hasPreviousReport' => true,
                    ],
                ],
            ],
            'tasks-preview-setup' => [
                ['label' => 'No preview.yml yet', 'data' => ['situation' => 'missing']],
                ['label' => 'Dev server not answering', 'data' => ['situation' => 'failing']],
            ],
            'tasks-record-walkthrough' => [
                ['label' => 'Current change', 'data' => []],
            ],
            'tasks-review-cases' => [
                ['label' => 'App runs', 'data' => ['pullRequest' => 'Pull request acme/shop#7: Show the total of an order', 'baseSha' => str_repeat('a', 40), 'planPath' => '/var/lib/yak-cases/plan.json', 'dataPath' => '/var/lib/yak-cases', 'appUrl' => 'http://localhost:8000', 'appError' => null, 'request' => null, 'earlierPlan' => null]],
                ['label' => 'A case in words', 'data' => ['pullRequest' => 'Pull request acme/shop#7: Show the total of an order', 'baseSha' => str_repeat('a', 40), 'planPath' => '/var/lib/yak-cases/plan.json', 'dataPath' => '/var/lib/yak-cases', 'appUrl' => null, 'appError' => 'The app did not answer at /up', 'request' => 'An order with 200 lines', 'earlierPlan' => '{"cases": []}']],
            ],
            'tasks-review-video' => [
                ['label' => 'App runs', 'data' => ['pullRequest' => 'Pull request acme/shop#7: Show the total of an order', 'baseSha' => str_repeat('a', 40), 'appUrl' => 'http://localhost:8000', 'cases' => '{"cases": []}']],
            ],
            'tasks-follow-up' => [
                [
                    'label' => 'Requested change',
                    'data' => [
                        'instructions' => 'Can you also add a test for the case where the webhook payload is missing the customer_id?',
                        'answerOnly' => false,
                    ],
                ],
                [
                    'label' => 'Question only',
                    'data' => [
                        'instructions' => 'Why does the retry stop after three attempts instead of five?',
                        'answerOnly' => true,
                    ],
                ],
            ],
            'tasks-review' => [
                [
                    'label' => 'Typical PR',
                    'data' => [
                        'prNumber' => 42,
                        'prTitle' => 'Add retry-on-timeout to the geocode client',
                        'prBody' => "Fixes GEO-1234.\n\nThe geocode client was bailing after the first 5xx. Add exponential backoff retry up to 3 attempts.",
                        'prAuthor' => 'alexmorgan',
                        'baseBranch' => 'main',
                        'headBranch' => 'geo-1234-retry-timeout',
                        'diffSummary' => " app/Services/GeocodeClient.php | 18 +++++++++++++++---\n tests/Unit/GeocodeClientTest.php | 24 ++++++++++++++++++++++\n 2 files changed, 39 insertions(+), 3 deletions(-)",
                        'reviewScope' => 'full',
                        'reviewBase' => 'abc123',
                        'changedFiles' => ['app/Services/GeocodeClient.php', 'tests/Unit/GeocodeClientTest.php'],
                        'repoAgentInstructions' => 'Use Laravel 13 conventions. Pest for tests.',
                        'deepReviewAvailable' => false,
                        'pathExcludes' => ['vendor/**', 'node_modules/**'],
                        'linearTicket' => [
                            'identifier' => 'GEO-1234',
                            'title' => 'Add retry on timeout',
                            'description' => 'Users are seeing geocode requests fail silently on transient 502s.',
                            'url' => 'https://linear.app/geocodio/issue/GEO-1234',
                        ],
                    ],
                ],
            ],
            'tasks-review-deep' => [
                [
                    'label' => 'Critical change',
                    'data' => [
                        'prNumber' => 42,
                        'prTitle' => 'Refund a charge once',
                        'prBody' => 'Moves the refund payout behind a lock.',
                        'prAuthor' => 'octocat',
                        'baseBranch' => 'main',
                        'headBranch' => 'refund-lock',
                        'diffSummary' => " app/Billing/Refunds.php | 18 +++++++++++++++---\n tests/Feature/RefundsTest.php | 24 ++++++++++++++++++++++\n 2 files changed, 39 insertions(+), 3 deletions(-)",
                        'reviewScope' => 'full',
                        'reviewBase' => 'abc123',
                        'changedFiles' => ['app/Billing/Refunds.php', 'tests/Feature/RefundsTest.php'],
                        'repoAgentInstructions' => 'Use Pest for tests.',
                        'pathExcludes' => ['vendor/**'],
                        'linearTicket' => null,
                        'plan' => [
                            'should_run' => true,
                            'reasons' => [['code' => 'risk', 'text' => 'the change touches billing code']],
                            'is_critical' => true,
                            'specialists' => [
                                [
                                    'name' => 'logic',
                                    'model' => 'fable',
                                    'runs' => 2,
                                    'file_orders' => [
                                        ['app/Billing/Refunds.php', 'tests/Feature/RefundsTest.php'],
                                        ['tests/Feature/RefundsTest.php', 'app/Billing/Refunds.php'],
                                    ],
                                ],
                                [
                                    'name' => 'tests',
                                    'model' => 'sonnet',
                                    'runs' => 1,
                                    'file_orders' => [['app/Billing/Refunds.php', 'tests/Feature/RefundsTest.php']],
                                ],
                            ],
                            'optional_specialists' => [['name' => 'performance', 'model' => 'opus']],
                        ],
                        'fastFindings' => [
                            ['number' => 1, 'file' => 'app/Billing/Refunds.php', 'line' => 88, 'severity' => 'should_fix', 'category' => 'Correctness', 'body' => 'The balance is read before the lock is taken.'],
                        ],
                        'fastSummary' => '- Moves the refund payout behind a lock.',
                        'diffPath' => '/tmp/yak-deep-review/diff.patch',
                        'optionalWhen' => ['performance' => 'the diff touches database queries, loops over collections, request handlers, or calls to other services.'],
                        'timeBudgetMinutes' => 25,
                        'stepLimit' => 300,
                    ],
                ],
            ],
            'channels-sentry' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-repo-routing' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-concern-classifier' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-same-cause-check' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-slack-reply-check' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-risk-area-guess' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-task-intent' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-yak-request-intent' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-description-summary' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-task-title' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-pr-title' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'agents-pr-notes' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'partials-clarification-contract' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'partials-several-people' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'partials-github-issue' => [
                [
                    'label' => 'An issue with text',
                    'data' => ['number' => 127, 'title' => 'CSV export stops at rows without a date', 'body' => "```\nThe file ends in the middle.\n```"],
                ],
            ],
            'partials-public-repo' => [
                [
                    'label' => 'A public repository',
                    'data' => ['repo' => 'acme/open', 'connectionsOn' => false, 'sentryOn' => false],
                ],
                [
                    'label' => 'A public repository, started by a Sentry alert',
                    'data' => ['repo' => 'acme/open', 'connectionsOn' => false, 'sentryOn' => true],
                ],
                [
                    'label' => 'A public repository with connections on',
                    'data' => ['repo' => 'acme/open', 'connectionsOn' => true, 'sentryOn' => false],
                ],
            ],
            'partials-sensitive-connections' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'partials-visual-capture' => [
                [
                    'label' => 'Static content',
                    'data' => [],
                ],
            ],
            'partials-wrong-repository' => [
                [
                    'label' => 'Two other repositories',
                    'data' => [
                        'otherRepositories' => [
                            ['slug' => 'acme/api', 'description' => 'Public REST API'],
                            ['slug' => 'acme/billing', 'description' => ''],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<int, Fixture>
     */
    public static function for(string $slug): array
    {
        return self::all()[$slug] ?? [['label' => 'Default', 'data' => []]];
    }

    /**
     * Returns the first fixture's data, or an empty array. Used by save-time
     * validation to dry-render content before persisting.
     *
     * @return array<string, mixed>
     */
    public static function firstData(string $slug): array
    {
        $fixtures = self::for($slug);

        return $fixtures[0]['data'] ?? [];
    }
}
