<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Models\Artifact;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Tasks\AppMediaLinks;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

const APP_PR_ASSET = 'f38ea4ee-97ce-48fc-a48e-a049c20f7cd4';

beforeEach(function () {
    config(['app.url' => 'https://yak.example.com']);
    URL::forceRootUrl('https://yak.example.com');
    URL::forceScheme('https');
    Storage::fake('artifacts');
    Repository::factory()->create(['slug' => 'example/api', 'github_full_name' => 'example/api']);
    $this->user = User::factory()->create(['name' => 'Test person']);
});

/** @param  array<string, mixed>  $attributes */
function appMediaTask(array $attributes = []): YakTask
{
    return YakTask::factory()->create($attributes + [
        'public_id' => 'k3m9p2qa', 'repo' => 'example/api', 'mode' => TaskMode::Fix, 'status' => TaskStatus::Success,
        'description' => 'Upgrade the payments SDK', 'started_by_user_id' => test()->user->id, 'thread_id' => null,
    ]);
}

function appReviewMediaTask(): YakTask
{
    return appMediaTask(['mode' => TaskMode::Review, 'context' => json_encode([
        'pr_number' => 42, 'body' => '![shot](https://github.com/user-attachments/assets/' . APP_PR_ASSET . ')',
    ])]);
}

function appLinkMinutes(string $url): int
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return (int) round(((int) $query['expires'] - now()->timestamp) / 60);
}

/** Answers like GitHub and keeps the time limits of each call. */
function appImageGitHub(ArrayObject $calls): void
{
    Http::fake(function ($request, array $options) use ($calls) {
        $calls[] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];

        return str_contains($request->url(), 'api.github.com')
            ? Http::response('<img src="https://private-user-images.githubusercontent.com/1/2-' . APP_PR_ASSET . '.png?jwt=abc">')
            : Http::response('png-bytes', 200, ['Content-Type' => 'image/png']);
    });
}

it('rewrites session-only links in the task detail to signed app links', function () {
    $headers = phoneHeadersFor($this->user);
    $response = $this->getJson(appTaskPath(appReviewMediaTask()), $headers)->assertOk();

    $image = $response->json('thread.0.bodyHtml');
    expect($image)->toContain('https://yak.example.com/app-media/tasks/k3m9p2qa/pr-images/' . APP_PR_ASSET . '?', 'signature=');
    preg_match('#src="([^"]+)"#', $image, $source);
    expect(appLinkMinutes(html_entity_decode($source[1])))->toBe(30);
    expect(str_replace('\\/', '/', $response->getContent()))->not->toMatch('#(?<!app-media)/tasks/[a-z0-9]+/pr-images#');

    $fixTask = appMediaTask(['public_id' => 'n4q8r2xd']);
    $attachment = TaskAttachment::factory()->for($fixTask, 'task')->create(['original_name' => 'before.png']);
    $response = $this->getJson(appTaskPath($fixTask), $headers)->assertOk();

    $url = $response->json('thread.0.attachments.0.url');
    expect($url)->toStartWith("https://yak.example.com/app-media/task-attachments/{$attachment->id}?")
        ->and(appLinkMinutes($url))->toBe(30)
        ->and($response->json('thread.0.attachments.0.downloadUrl'))->toContain('download=1')
        ->and(str_replace('\\/', '/', $response->getContent()))->not->toMatch('#(?<!app-media)/task-attachments/#');
});

it('serves a signed attachment without a session, and nothing for an unsigned, moved or expired link', function () {
    $task = appMediaTask();
    Storage::disk('artifacts')->put('attachments/a/before.png', 'png-bytes');
    [$attachment, $other] = TaskAttachment::factory()->count(2)->for($task, 'task')->create(['disk_path' => 'attachments/a/before.png', 'original_name' => 'before.png', 'mime_type' => 'image/png']);
    $url = AppMediaLinks::forAttachment($attachment);

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertStreamedContent('png-bytes');
    $this->get("https://yak.example.com/app-media/task-attachments/{$attachment->id}")->assertForbidden()->assertDontSee('png-bytes');
    $this->get(str_replace("task-attachments/{$attachment->id}", "task-attachments/{$other->id}", $url))->assertForbidden()->assertDontSee('png-bytes');
    $this->travel(31)->minutes();
    $this->get($url)->assertForbidden()->assertDontSee('png-bytes');
});

it('rewrites research artifact links to signed file links', function () {
    $task = appMediaTask(['mode' => TaskMode::Research, 'result_summary' => 'Done.', 'started_at' => now()->subMinute(), 'completed_at' => now()]);
    Storage::disk('artifacts')->put('research.html', '<p>report</p>');
    Artifact::factory()->research()->create(['yak_task_id' => $task->id]);

    $response = $this->getJson(appTaskPath($task), phoneHeadersFor($this->user))->assertOk();

    $artifactUrl = $response->json('task.researchArtifactUrl');
    $entryUrl = collect($response->json('thread'))->flatMap(fn (array $entry) => $entry['links'] ?? [])->firstWhere('label', 'View research artifact')['url'] ?? '';
    foreach ([$artifactUrl, $entryUrl] as $url) {
        expect($url)->toStartWith('https://yak.example.com/artifacts/k3m9p2qa/research.html?')->and(appLinkMinutes($url))->toBe(30);
    }
    expect(str_replace('\\/', '/', $response->getContent()))->not->toContain('/viewer/');

    // A fresh client: nobody is signed in.
    $this->app['auth']->forgetGuards();
    $file = $this->get($artifactUrl)->assertOk()->baseResponse->getFile();
    expect(file_get_contents($file->getPathname()))->toBe('<p>report</p>');
    $this->travel(31)->minutes();
    $this->get($artifactUrl)->assertForbidden();
});

describe('signed pull request images', function () {
    beforeEach(function () {
        config()->set('yak.channels.github.installation_id', 99999);
        GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
        $this->reviewTask = appReviewMediaTask();
        $this->imageLink = AppMediaLinks::forPullRequestImage('k3m9p2qa', APP_PR_ASSET);
        $this->calls = new ArrayObject;
    });

    it('serves a signed image without a session, with bounded calls, and then from the stored bytes', function () {
        appImageGitHub($this->calls);

        $this->get($this->imageLink)->assertOk()->assertHeader('Content-Type', 'image/png')->assertContent('png-bytes');
        $this->get($this->imageLink)->assertOk()->assertContent('png-bytes');

        expect($this->calls->getArrayCopy())->toBe([[3, 2], [3, 2]]);
    });

    it('refuses an unsigned, changed or expired link and an asset outside the stored body, asking GitHub nothing', function () {
        $unknown = '00000000-0000-0000-0000-000000000000';
        appImageGitHub($this->calls);

        $this->get('https://yak.example.com/app-media/tasks/k3m9p2qa/pr-images/' . APP_PR_ASSET)->assertForbidden();
        $this->get(str_replace(APP_PR_ASSET, $unknown, $this->imageLink))->assertForbidden();
        $this->get(AppMediaLinks::forPullRequestImage('k3m9p2qa', $unknown))->assertNotFound();
        $this->travel(31)->minutes();
        $this->get($this->imageLink)->assertForbidden();
        Http::assertNothingSent();
    });

    it('bounds the call and answers 503 when GitHub is unreachable', function () {
        Http::fake(function ($request, array $options) {
            $this->calls[] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];

            throw new ConnectionException('timed out');
        });

        $this->get($this->imageLink)->assertStatus(503);

        expect($this->calls)->not->toBeEmpty();
        foreach ($this->calls as $bounds) {
            expect($bounds)->toBe([3, 2]);
        }
    });

    it('keeps the web route timeouts', function () {
        appImageGitHub($this->calls);

        $this->actingAs($this->user)->get(route('tasks.pr-images.show', [$this->reviewTask, APP_PR_ASSET]))->assertOk();

        expect($this->calls[0][0])->not->toBe(3)
            ->and($this->calls[1][0])->toBe(8);
    });
});

it('leaves a link to another conversation as it is, so it gets no signature', function () {
    $task = appMediaTask();
    $other = appMediaTask(['public_id' => 'n4q8r2xd']);
    Artifact::factory()->research()->create(['yak_task_id' => $other->id]);
    $attachment = TaskAttachment::factory()->for($other, 'task')->create();
    $html = '<a href="https://yak.example.com/tasks/n4q8r2xd/pr-images/' . APP_PR_ASSET . '">a</a>'
        . '<a href="https://yak.example.com/task-attachments/' . $attachment->id . '">b</a>'
        . '<a href="https://yak.example.com/artifacts/n4q8r2xd/viewer/research.html">c</a>';

    expect((new AppMediaLinks($task))->rewrite($html))->toBe($html);
});
