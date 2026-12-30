<?php

use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Services\IncusSandboxManager;
use App\Services\Ssh\SandboxShellUser;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\IncusThreadSandboxManager;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/**
 * A GitHub that mints and ends tokens, and sandboxes that keep their token files. `git` and `gh` hold the token in
 * each sandbox by container, `asked` every scoped token request, `revoked` the installation tokens that ended. A git
 * token is named after its contents access and a counter (`write-1`), a gh token after what it may do.
 */
function repoTokenWorld(): object
{
    $key = testRsaKey();
    config()->set('yak.channels.github', ['app_id' => '999', 'private_key' => $key, 'installation_id' => 42] + (array) config('yak.channels.github'));
    config(['services.github.client_id' => 'client-id', 'services.github.client_secret' => 'client-secret']);

    $world = (object) [
        'git' => [], 'gh' => [], 'asked' => [], 'revoked' => [], 'wrappers' => [], 'gitTokens' => 0,
        'isAway' => false, 'isMintDown' => false, 'isWidened' => false, 'isStuck' => false,
        'isShellUserReady' => true, 'isShellSetupFailing' => false,
        'refreshes' => [], 'refreshError' => null, 'isRefreshDown' => false, 'nextTokens' => ['ghu_b', 'ghu_c'],
        'revokedUserTokens' => [], 'tokenStatus' => 204, 'grantTokens' => [], 'grantStatuses' => [],
        'installationRepositories' => ['acme/app' => true],
    ];

    Http::fake([
        'api.github.com/app/installations/42/access_tokens' => function (Request $request) use ($world) {
            if ($world->isAway) {
                return Http::response('', 503);
            }

            if (! isset($request['repositories'])) {
                return Http::response(['token' => 'installation', 'expires_at' => now()->addHour()->toIso8601String()], 201);
            }

            if ($world->isMintDown) {
                return Http::response('', 500);
            }

            $permissions = $request['permissions'];
            $world->asked[] = ['repositories' => $request['repositories'], 'permissions' => $permissions];
            $token = match (true) {
                array_diff(array_keys($permissions), ['contents', 'metadata', 'workflows']) === [] => "{$permissions['contents']}-" . ++$world->gitTokens,
                ($permissions['issues'] ?? null) === 'write' => 'ghs_bot',
                default => 'ghs_read',
            };

            return Http::response(['token' => $token, 'repository_selection' => $world->isWidened ? 'all' : 'selected', 'repositories' => array_map(fn (string $name): array => ['name' => $name], $request['repositories']), 'permissions' => $permissions], 201);
        },
        'api.github.com/app/installations/42' => fn () => $world->isAway ? Http::response('', 503) : Http::response(['account' => ['login' => 'acme'], 'permissions' => ['contents' => 'write', 'metadata' => 'read', 'issues' => 'write', 'pull_requests' => 'write']]),
        'api.github.com/installation/repositories*' => function () use ($world) {
            if ($world->isAway) {
                return Http::response('', 503);
            }

            $listed = [];

            foreach ($world->installationRepositories as $fullName => $isPrivate) {
                $listed[] = ['id' => crc32($fullName), 'full_name' => $fullName, 'name' => explode('/', $fullName)[1], 'default_branch' => 'main', 'clone_url' => "https://github.com/{$fullName}.git", 'private' => $isPrivate];
            }

            return Http::response(['total_count' => count($listed), 'repositories' => $listed]);
        },
        'api.github.com/installation/token' => function (Request $request) use ($world) {
            if ($world->isAway) {
                return Http::response('', 503);
            }

            $world->revoked[] = str_replace('Bearer ', '', $request->header('Authorization')[0]);

            return Http::response('', 204);
        },
        'api.github.com/applications/client-id/token' => function (Request $request) use ($world) {
            $world->revokedUserTokens[] = $request['access_token'];

            return Http::response(null, $world->tokenStatus);
        },
        'api.github.com/applications/client-id/grant' => function (Request $request) use ($world) {
            $world->grantTokens[] = $request['access_token'];

            return Http::response(null, array_shift($world->grantStatuses) ?? 204);
        },
        'github.com/login/oauth/access_token' => function (Request $request) use ($world) {
            $world->refreshes[] = $request['refresh_token'];

            return match (true) {
                $world->isRefreshDown => Http::response('', 503),
                $world->refreshError !== null => Http::response(['error' => $world->refreshError]),
                default => Http::response(['access_token' => array_shift($world->nextTokens), 'refresh_token' => 'ghr_next', 'expires_in' => 28800, 'refresh_token_expires_in' => 15897600]),
            };
        },
    ]);

    $sandboxes = Mockery::mock(IncusThreadSandboxManager::class)->shouldIgnoreMissing();
    $sandboxes->shouldReceive('availableMemoryBytes', 'totalMemoryBytes')->andReturn(64 * 1024 ** 3);
    $sandboxes->shouldReceive('cpuCores')->andReturn(16);
    $sandboxes->shouldReceive('reconcile')->andReturnUsing(fn (Thread $thread): ThreadSandboxState => $thread->sandbox_state);
    $sandboxes->shouldReceive('containerName')->andReturnUsing(fn (Thread $thread): string => $thread->sandbox_container ?? "yak-thread-{$thread->id}");
    $sandboxes->shouldReceive('copyFrom')->andReturnUsing(function (Thread $source, Thread $target) use ($world): void {
        $world->git["yak-thread-{$target->id}"] = $world->git[$source->sandbox_container];
    });
    $sandboxes->shouldReceive('exec')->andReturnUsing(function (Thread $thread, array $command, ?string $stdin = null) use ($world) {
        if ($world->isStuck) {
            return Process::result(exitCode: 1);
        }

        if ($command === ['test', '-e', SandboxShellUser::MARKER]) {
            return Process::result(exitCode: $world->isShellUserReady ? 0 : 1);
        }

        if ($world->isShellSetupFailing && $command[0] === 'sh' && str_contains((string) ($command[2] ?? ''), 'base64 -d')) {
            return Process::result('', 'E: failed', 100);
        }

        $box = $thread->sandbox_container ?? "yak-thread-{$thread->id}";
        $file = ['/home/yak/.config/yak/git-token' => 'git', '/home/yak/.config/yak/gh-token' => 'gh'][end($command)] ?? null;

        if ($file !== null) {
            if ($command[0] === 'rm') {
                unset($world->{$file}[$box]);
            } else {
                $world->{$file}[$box] = $stdin;
            }
        }

        return Process::result();
    });
    app()->instance(SandboxManager::class, $sandboxes);
    $incus = Mockery::mock(IncusSandboxManager::class)->shouldIgnoreMissing();
    $incus->shouldReceive('isTemplateUpToDate', 'hasSnapshot')->andReturn(true);
    $incus->shouldReceive('installGhWrapper')->andReturnUsing(function (string $container) use ($world): void {
        $world->wrappers[] = $container;
    });
    app()->instance(IncusSandboxManager::class, $incus);

    return $world;
}
