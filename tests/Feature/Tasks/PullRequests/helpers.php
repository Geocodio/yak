<?php

use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/**
 * Fakes the GitHub calls around opening a pull request for `org/my-repo`, with a stored installation token so that
 * nothing signs a JWT. `$answers` come before the defaults.
 *
 * @param  array<string, mixed>  $answers
 * @param  array<string, mixed>  $repository
 */
function tasksG1GitHub(array $answers = [], array $repository = []): Repository
{
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
    Process::fake();
    Http::fake($answers + [
        'api.github.com/repos/*/pulls?*' => Http::response([]),
        'api.github.com/repos/*/pulls' => Http::response(['number' => 5, 'html_url' => 'https://github.com/org/my-repo/pull/5'], 201),
        'api.github.com/repos/*/issues/*/labels' => Http::response(['ok' => true]),
        'api.github.com/repos/*/issues/*/assignees' => Http::response([], 201),
        'api.github.com/repos/*/assignees/*' => Http::response('', 204),
        'api.github.com/repos/*/compare/*' => Http::response(['files' => [['filename' => 'app/Widget.php']]]),
    ]);

    return Repository::factory()->create($repository + ['slug' => 'org/my-repo']);
}

/** @param  array<string, mixed>  $attributes */
function tasksG1Task(array $attributes = []): YakTask
{
    return YakTask::factory()->awaitingCi()->create($attributes + ['repo' => 'org/my-repo', 'branch_name' => 'yak/FIX-1', 'source' => 'manual', 'description' => 'Fix broken auth', 'mode' => 'fix']);
}

/**
 * The body of the pull request that was sent.
 *
 * @return array<string, mixed>
 */
function tasksG1SentPull(): array
{
    $sent = Http::recorded(fn ($request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/repos/org/my-repo/pulls'));
    expect($sent)->toHaveCount(1);

    return $sent->first()[0]->data();
}
