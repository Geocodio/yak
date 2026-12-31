<?php

use App\DataTransferObjects\RepositorySettings;
use App\Jobs\CommentOnBrokenConfigJob;
use App\Models\Repository;
use App\Services\RepositoryConfig;
use App\Services\RepositoryConfigParser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    configureFakeGitHubApp();
    // tests/Pest.php binds a fake; these tests use the real service.
    app()->forgetInstance(RepositoryConfig::class);
    Queue::fake();

    $this->github = $github = new class
    {
        public string $headSha = '';

        /** 0 throws a transport error */
        public int $branchStatus = 200;

        public int $contentsStatus = 200;

        public bool $pullsThrow = false;

        public bool $pullsEmpty = false;

        /** @var array<string, string> */
        public array $files = [];
    };
    $answer = function (int $status, Closure $body) {
        if ($status === 0) {
            throw new ConnectionException('Connection timed out');
        }

        return $status === 200 ? $body() : Http::response('', $status);
    };

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_token', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/branches/*' => fn () => $answer($github->branchStatus, fn () => Http::response(['commit' => ['sha' => $github->headSha]])),
        'api.github.com/repos/acme/api/contents/*' => fn (Request $request) => $answer($github->contentsStatus, function () use ($github, $request) {
            $name = basename((string) parse_url($request->url(), PHP_URL_PATH));

            return isset($github->files[$name]) ? Http::response($github->files[$name]) : Http::response(['message' => 'Not Found'], 404);
        }),
        'api.github.com/repos/acme/api/commits/*/pulls' => function () use ($github) {
            if ($github->pullsThrow) {
                throw new ConnectionException('Connection timed out');
            }

            return Http::response($github->pullsEmpty ? [] : [
                ['number' => 1482, 'title' => 'Loosen review limits', 'html_url' => 'https://github.com/acme/api/pull/1482', 'merged_at' => '2026-10-09T10:00:00Z'],
            ]);
        },
    ]);

    $this->repository = Repository::factory()->create([
        'slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main',
        'ci_system' => 'github_actions', 'description' => 'From the database',
    ]);
});

/** The default branch moves to commit `$sha` with these `.yak/` files, and Yak hears of the push. */
function reviewsG5Push(int $sha, array $files): RepositorySettings
{
    $test = test();
    $test->github->headSha = str_repeat((string) $sha, 40);
    $test->github->files = $files;
    app(RepositoryConfig::class)->forget($test->repository);

    return $test->repository->refresh()->settings();
}

function reviewsG5Gate(string $mode): array
{
    return ['config.yml' => "version: 1\nco_owner_gate:\n  mode: {$mode}\n"];
}

function reviewsG5Ci(string $ci): array
{
    return ['config.yml' => "version: 1\nci: {$ci}\n"];
}

it('reads the files at the head of the default branch, once per head, and lets them win over the database', function (): void {
    $settings = reviewsG5Push(1, []);
    expect([$settings->ciSystem(), $settings->description()])->toBe(['github_actions', 'From the database']);

    $settings = reviewsG5Push(2, reviewsG5Ci('drone'));
    expect([$settings->ciSystem(), $settings->description()])->toBe(['drone', 'From the database']);

    $sha = str_repeat('2', 40);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/branches/main'));
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), "/contents/.yak/config.yml?ref={$sha}"));
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '/contents/') && preg_match('/ref=(1{40}|2{40})$/', $request->url()) !== 1);

    $sent = Http::recorded()->count();
    $this->repository->refresh()->settings();
    $this->repository->refresh()->settings();
    Http::assertSentCount($sent);

    // The same content at a newer head keeps the commit it became valid at.
    $settings = reviewsG5Push(3, reviewsG5Ci('drone'));
    expect($settings->snapshot->commitSha)->toBe(str_repeat('3', 40))
        ->and($settings->snapshot->file('config.yml')->validCommitSha)->toBe($sha)
        ->and(reviewsG5Push(4, [])->ciSystem())->toBe('github_actions');
});

it('keeps the last valid version of a broken file and asks for one comment on the pull request that broke it', function (): void {
    expect(reviewsG5Push(1, reviewsG5Ci('jenkins'))->snapshot->file('config.yml')->data)->toBeNull()
        ->and($this->repository->settings()->ciSystem())->toBe('github_actions');
    reviewsG5Push(2, reviewsG5Ci('drone'));
    Queue::fake();

    $settings = reviewsG5Push(3, reviewsG5Ci('jenkins'));
    $file = $settings->snapshot->file('config.yml');

    expect($settings->ciSystem())->toBe('drone')
        ->and($file->validCommitSha)->toBe(str_repeat('2', 40))
        ->and($file->errorCommitSha)->toBe(str_repeat('3', 40))
        ->and($file->error)->toContain('ci')
        ->and($file->errorPullRequest['number'])->toBe(1482);

    reviewsG5Push(4, reviewsG5Ci('jenkins'));

    Queue::assertPushed(CommentOnBrokenConfigJob::class, 1);
    Queue::assertPushed(CommentOnBrokenConfigJob::class, fn ($job): bool => $job->fileName === 'config.yml' && $job->errorCommitSha === str_repeat('3', 40));
});

it('queues no comment when the broken commit has no pull request', function (): void {
    $this->github->pullsEmpty = true;

    reviewsG5Push(2, reviewsG5Ci('jenkins'));

    Queue::assertNotPushed(CommentOnBrokenConfigJob::class);
});

it('keeps what it read before while GitHub fails, and records why', function (string $request, int $status): void {
    reviewsG5Push(1, reviewsG5Ci('drone'));
    $request === 'branch' ? $this->github->branchStatus = $status : $this->github->contentsStatus = $status;

    $settings = reviewsG5Push(2, []);

    expect($settings->ciSystem())->toBe('drone')
        ->and($settings->snapshot->state)->toBe('unreachable')
        ->and($this->repository->refresh()->config_read_error)->not->toBeNull();
})->with(['branch', 'contents'])->with([503, 0]);

it('treats a missing default branch as unreachable, and asks nothing without a GitHub app', function (): void {
    $this->github->branchStatus = 404;
    $settings = $this->repository->settings();

    expect([$settings->snapshot->state, $settings->ciSystem()])->toBe(['unreachable', 'github_actions']);

    config()->set('yak.channels.github.installation_id', 0);
    $sent = Http::recorded()->count();

    expect($this->repository->refresh()->settings()->snapshot->state)->toBe('unavailable');
    Http::assertSentCount($sent);
});

it('waits a minute after a failed read before it asks GitHub again', function (string $request): void {
    $request === 'branch' ? $this->github->branchStatus = 0 : $this->github->contentsStatus = 503;
    $this->github->headSha = str_repeat('1', 40);
    $this->github->files = reviewsG5Ci('drone');
    $this->repository->settings();
    $sent = Http::recorded()->count();

    $this->github->branchStatus = $this->github->contentsStatus = 200;
    $this->travel(30)->seconds();
    $this->repository->refresh()->settings();
    Http::assertSentCount($sent);

    $this->travel(31)->seconds();
    expect($this->repository->refresh()->settings()->ciSystem())->toBe('drone')
        ->and($this->repository->refresh()->config_read_error)->toBeNull();

    // A push is news, so it does not wait out the minute.
    $this->github->branchStatus = 503;
    reviewsG5Push(2, []);
    $this->github->branchStatus = 200;
    expect(reviewsG5Push(3, reviewsG5Ci('none'))->ciSystem())->toBe('none');
})->with(['branch', 'contents']);

it('keeps the co-owner gate enforced through a broken file or an outage, until a valid file turns it off', function (): void {
    expect(reviewsG5Push(1, reviewsG5Gate('enforce'))->coOwnerGateMode())->toBe('enforce')
        ->and(reviewsG5Push(2, reviewsG5Gate('maybe'))->coOwnerGateMode())->toBe('enforce')
        ->and(reviewsG5Push(3, reviewsG5Gate('off'))->coOwnerGateMode())->toBe('off')
        ->and(reviewsG5Push(4, reviewsG5Gate('maybe'))->coOwnerGateMode())->toBe('enforce')
        ->and(reviewsG5Push(5, reviewsG5Gate('off'))->coOwnerGateMode())->toBe('off');

    $this->github->branchStatus = 503;

    expect(reviewsG5Push(6, [])->coOwnerGateMode())->toBe('enforce');
});

it('keeps nothing of a read that failed half way', function (): void {
    $this->github->pullsThrow = true;

    $settings = reviewsG5Push(1, reviewsG5Gate('enforce') + ['preview.yml' => "port: 99999999\n"]);

    expect($settings->snapshot->state)->toBe('unreachable')
        ->and($this->repository->refresh()->co_owner_gate_enforced_at)->toBeNull()
        ->and($this->repository->configFiles()->count())->toBe(0)
        ->and(Http::recorded(fn (Request $request): bool => str_contains($request->url(), '/contents/'))->count())->toBe(count(RepositoryConfigParser::FILES));
});
