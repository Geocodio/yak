<?php

use App\Models\GitHubInstallationToken;
use App\Providers\ChannelServiceProvider;
use Illuminate\Testing\TestResponse;

/** The GitHub App with webhooks on, the `/yak` prefixes, and a token so no request has to be signed. */
function useCommentWebhooks(): void
{
    config()->set('yak.channels.github', [
        'app_id' => '123',
        'private_key' => 'key',
        'webhook_secret' => 'secret',
        'app_bot_login' => 'yak-bot[bot]',
        'installation_id' => 99,
    ]);
    config()->set('yak.followup.github_prefixes', '/yak,@yak-bot[bot],yak:');
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 't', 'expires_at' => now()->addHour()]);
    (new ChannelServiceProvider(app()))->boot();
}

/** @param  array<string, mixed>  $payload */
function postCommentDelivery(string $event, array $payload, ?string $signature = null): TestResponse
{
    return test()->postJson('/webhooks/github', $payload, [
        'X-GitHub-Event' => $event,
        'X-Hub-Signature-256' => $signature ?? 'sha256=' . hash_hmac('sha256', (string) json_encode($payload), 'secret'),
    ]);
}

/**
 * The GitHub account of the person who writes in an event.
 *
 * @return array{login: string, id: int, type: string}
 */
function commentAuthor(string $login = 'alex', int $id = TEST_GITHUB_PERSON_ID, string $type = 'User'): array
{
    return ['login' => $login, 'id' => $id, 'type' => $type];
}

/**
 * A new comment on the conversation of a pull request, as `issue_comment` sends it.
 *
 * @param  array<string, mixed>|null  $user
 * @return array<string, mixed>
 */
function pullRequestCommentEvent(string $body, ?array $user = null, string $repo = 'acme/web', int $number = 9, ?string $prAuthor = null): array
{
    return [
        'action' => 'created',
        'issue' => ['number' => $number, 'user' => ['login' => $prAuthor], 'pull_request' => ['html_url' => "https://github.com/{$repo}/pull/{$number}"]],
        'comment' => ['id' => 42, 'body' => $body, 'user' => $user ?? commentAuthor()],
        'repository' => ['full_name' => $repo],
    ];
}

/**
 * A submitted review, as `pull_request_review` sends it.
 *
 * @param  array<string, mixed>|null  $user
 * @return array<string, mixed>
 */
function submittedReviewEvent(string $body, ?array $user = null, string $repo = 'acme/web', int $number = 9): array
{
    return [
        'action' => 'submitted',
        'review' => ['id' => 500, 'state' => 'commented', 'body' => $body, 'user' => $user ?? commentAuthor()],
        'pull_request' => ['number' => $number, 'html_url' => "https://github.com/{$repo}/pull/{$number}"],
        'repository' => ['full_name' => $repo],
    ];
}

/**
 * A new comment on a line of a diff, as `pull_request_review_comment` sends it.
 *
 * @param  array<string, mixed>  $comment  fields that differ
 * @param  array<string, mixed>|null  $user
 * @return array<string, mixed>
 */
function lineCommentEvent(string $body, array $comment = [], ?array $user = null, string $repo = 'acme/web', int $number = 9): array
{
    return [
        'action' => 'created',
        'pull_request' => ['number' => $number, 'html_url' => "https://github.com/{$repo}/pull/{$number}"],
        'comment' => ['id' => 77, 'body' => $body, 'path' => 'app/Foo.php', 'line' => 42, 'diff_hunk' => '@@ -1 +1 @@', 'user' => $user ?? commentAuthor(), ...$comment],
        'repository' => ['full_name' => $repo],
    ];
}
