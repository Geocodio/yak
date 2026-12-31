<?php

use App\Models\Repository;
use App\Services\RepositoryConfigCheck;
use App\Services\RepositoryConfigParser;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    configureFakeGitHubApp();
    $this->repository = Repository::factory()->create(['github_full_name' => 'acme/api', 'default_branch' => 'main']);
    $this->pull = $pull = new class
    {
        /** @var array<string, string> .yak/ file name => content */
        public array $files = [];

        /** @var list<string> */
        public array $changed = ['.yak/config.yml'];

        public int $checkStatus = 201;

        public int $failingPage = 0;
    };

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/pulls/7/files*' => function (Request $request) use ($pull) {
            $page = (int) $request['page'];
            if ($page === $pull->failingPage) {
                return Http::response([], 500);
            }
            $names = $pull->failingPage === 2 ? array_fill(0, 100, 'app/a.php') : $pull->changed;

            return Http::response(array_map(fn (string $name): array => ['filename' => $name], $names));
        },
        'api.github.com/repos/acme/api/contents/.yak/*' => function (Request $request) use ($pull) {
            $name = basename((string) parse_url($request->url(), PHP_URL_PATH));

            return isset($pull->files[$name]) && str_contains($request->url(), 'ref=4d2e') ? Http::response($pull->files[$name]) : Http::response(['message' => 'Not Found'], 404);
        },
        'api.github.com/repos/acme/api/check-runs' => fn () => Http::response(['id' => 5], $pull->checkStatus),
    ]);
});

/** @return array<string, mixed>|null */
function reviewsG5Check(array $files): ?array
{
    test()->pull->files = $files;

    return app(RepositoryConfigCheck::class)->run(test()->repository, 7, '4d2e91a000000000000000000000000000000000');
}

function reviewsG5UnknownKeys(int $count): array
{
    return ['config.yml' => "version: 1\n" . implode('', array_map(fn (int $number): string => "bad{$number}: 1\n", range(1, $count)))];
}

it('posts nothing when the pull request touches no .yak file', function (): void {
    $this->pull->changed = ['app/Foo.php', 'docs/.yak/config.yml'];

    expect(reviewsG5Check([]))->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/check-runs'));
});

it('fails with a count, an annotation at the line and the problems of each file', function (): void {
    $payload = reviewsG5Check([
        'config.yml' => "version: 1\nreview:\n  enabeld: true\n  approval:\n    mode: shadow\n    max_lines: 8000\n",
        'preview.yml' => "port: 80\nhealth_probe_path: /up\n",
        'risk-profile.yml' => concernsYaml(),
    ]);

    expect([$payload['name'], $payload['head_sha'], $payload['status'], $payload['conclusion'], $payload['output']['title']])
        ->toBe(['yak / config', '4d2e91a000000000000000000000000000000000', 'completed', 'failure', '2 errors in .yak/config.yml'])
        ->and($payload['output']['summary'])->toContain('### .yak/config.yml', '- `review.enabeld`: unknown key', '- `review.approval.max_lines`:')
        ->toContain("### Passed\n\n- `.yak/preview.yml`", '- `.yak/risk-profile.yml`')
        ->toContain('[How .yak/ works](' . config('docs.base_url') . 'repo-config/)')
        ->and($payload['output']['annotations'][0])->toBe(['path' => '.yak/config.yml', 'start_line' => 3, 'end_line' => 3, 'annotation_level' => 'failure', 'message' => 'review.enabeld: unknown key']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/check-runs') && $request['conclusion'] === 'failure');
});

it('succeeds with what each file sets', function (): void {
    $payload = reviewsG5Check([
        'config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n",
        'preview.yml' => "port: 80\nhealth_probe_path: /up\n",
        'risk-profile.yml' => concernsYaml(),
        'AGENTS.md' => str_repeat('a', 1240),
        'preview.sh' => 'make',
    ]);

    expect([$payload['conclusion'], $payload['output']['title'], $payload['output']['annotations']])->toBe(['success', '.yak/ is valid', []])
        ->and($payload['output']['summary'])
        ->toContain('| `config.yml` | Valid. Co-owner gate: **enforce**. |')
        ->toContain('| `preview.yml` | Valid. Port 80, health probe `/up`. |')
        ->toContain('| `risk-profile.yml` | Valid. 2 concerns (1 always human, 1 when tested). |')
        ->toContain('| `AGENTS.md` | Valid. 1,240 characters. |')
        ->toContain('| `preview.sh` | Valid. |')
        ->toContain('no fallback owner resolves')
        ->toContain('merges into `main`');
});

it('says what counts for a gate mode that config.yml leaves out, and returns the payload GitHub refused', function (): void {
    config(['yak.co_owner_gate.default_mode' => 'off']);
    $this->pull->checkStatus = 403;

    $payload = reviewsG5Check(['config.yml' => "version: 1\n"]);

    expect($payload['conclusion'])->toBe('success')
        ->and($payload['output']['summary'])
        ->toContain('Co-owner gate: **not set**, so it is **off**.')
        ->not->toContain('no fallback owner');

    // The mode that counts also decides whether a missing fallback owner matters.
    config(['yak.co_owner_gate.default_mode' => 'enforce']);

    expect(reviewsG5Check(['config.yml' => "version: 1\n"])['output']['summary'])
        ->toContain('so it is **enforce**.')
        ->toContain('no fallback owner resolves');
});

it('fails a version 1 risk profile and reports a commit with no .yak file left', function (): void {
    $payload = reviewsG5Check(['risk-profile.yml' => "version: 1\nareas: []\n"]);

    expect($payload['conclusion'])->toBe('failure')
        ->and($payload['output']['title'])->toEndWith('in .yak/risk-profile.yml')
        ->and($payload['output']['summary'])->toContain('`version`');

    $payload = reviewsG5Check([]);

    expect([$payload['conclusion'], $payload['output']['title']])->toBe(['success', 'No .yak/ files in this commit'])
        ->and($payload['output']['summary'])->toContain('no `.yak/` files');
});

it('lists at most 30 problems of a file, annotates at most 50 and stops counting at 101', function (): void {
    $payload = reviewsG5Check(reviewsG5UnknownKeys(40));

    expect(substr_count($payload['output']['summary'], 'unknown key'))->toBe(30)
        ->and($payload['output']['summary'])->toContain('- and 10 more')
        ->and($payload['output']['annotations'])->toHaveCount(40);

    $payload = reviewsG5Check(reviewsG5UnknownKeys(5000));

    expect($payload['output']['title'])->toBe('101 errors in .yak/config.yml')
        ->and($payload['output']['annotations'])->toHaveCount(50)
        ->and($payload['output']['annotations'][49]['message'])->toBe('bad50: unknown key')
        ->and(app(RepositoryConfigParser::class)->parse('config.yml', reviewsG5UnknownKeys(5000)['config.yml'])['errors'])
        ->toHaveCount(101)
        ->toContain('… and 4900 more errors');
});

it('throws when a page of the file listing cannot be read', function (int $page): void {
    $this->pull->failingPage = $page;

    reviewsG5Check(['config.yml' => "version: 1\n"]);
})->with([1, 2])->throws(RequestException::class);
