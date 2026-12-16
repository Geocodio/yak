<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\ApiRequestInput;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Enums\ThreadOwnerSide;
use App\Exceptions\ApiRequestRefused;
use App\Jobs\Threads\ExpireApiRequestToolCallJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use App\Services\Walkthroughs\WalkthroughTurn;
use InvalidArgumentException;
use Throwable;

/**
 * Serves the `send_api_request` tool and passes every other tool to the router it wraps. The row is made here and sent
 * by SendApiRequestJob; the answer comes from ApiToolAnswer when the row ends, or from ExpireApiRequestToolCallJob
 * after 100 seconds. Yak compares the status with `expected_status`, never Claude.
 */
class ApiRequestToolRouter implements YakToolRouter
{
    public const MAXIMUM_SHOWN_PATHS = 3;

    public const MAXIMUM_SHOWN_PATH_LENGTH = 200;

    public function __construct(private readonly YakToolRouter $inner) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return match ($call->tool) {
            'send_api_request' => $this->send($thread, $call),
            default => $this->inner->handle($thread, $call),
        };
    }

    private function send(Thread $thread, YakToolCall $call): YakToolResult
    {
        $input = $call->input;
        $name = is_string($input['name'] ?? null) ? mb_substr(trim($input['name']), 0, 200) : '';
        $expected = $input['expected_status'] ?? null;
        $shows = $input['shows'] ?? [];
        $isKept = ($input['keep'] ?? true) !== false || ($input['base_branch_port'] ?? null) !== null;
        $app = is_string($input['app'] ?? null) && $input['app'] !== '' ? $input['app'] : null;

        if ($name === '' || ! is_int($expected) || $expected < 100 || $expected > 599) {
            return new YakToolResult(true, 'A request needs a name and an expected_status between 100 and 599.');
        }

        if (! is_array($shows) || count($shows) > self::MAXIMUM_SHOWN_PATHS || array_filter($shows, fn (mixed $path): bool => ! is_string($path) || $path === '' || mb_strlen($path) > self::MAXIMUM_SHOWN_PATH_LENGTH) !== []) {
            return new YakToolResult(true, 'shows takes at most ' . self::MAXIMUM_SHOWN_PATHS . ' paths into the JSON answer, each at most ' . self::MAXIMUM_SHOWN_PATH_LENGTH . ' characters, such as data.0.status.');
        }

        if ($app !== null && ! app(ThreadPreviewDevServer::class)->declaresApp($thread, $app)) {
            $names = array_map(fn ($declared): string => $declared->name, app(ThreadPreviewDevServer::class)->cachedManifest($thread)->apps ?? []);

            return new YakToolResult(true, "This branch has no app named {$app} in its preview settings. " . (count($names) > 1 ? 'Apps: ' . implode(', ', $names) . '.' : 'It has only the default app, so leave app out.'));
        }

        $thread->refresh();

        if ($thread->owner_side === ThreadOwnerSide::Device) {
            return new YakToolResult(true, 'The app runs on the computer of the person, not in a sandbox, so this tool cannot reach it. Ask the person to send the request from there.');
        }

        try {
            $request = ApiRequestInput::fromArray([
                'method' => $input['method'] ?? 'GET',
                'path' => $input['path'] ?? null,
                'parameters' => $this->rows($input['parameters'] ?? []),
                'headers' => $this->rows($input['headers'] ?? []),
                'body' => $input['body'] ?? '',
                'keyLabel' => $this->keyLabel($thread, $input['key'] ?? null, $app),
            ]);

            $activeTurn = ThreadTurns::activeTurn($thread);
            $turnId = $activeTurn?->id;
            $port = $input['base_branch_port'] ?? null;
            $baseFingerprint = null;

            if ($port !== null) {
                if (! is_int($port) || $port < 1024 || $port > 65535) {
                    throw new ApiRequestRefused('base_branch_port is a port between 1024 and 65535.');
                }

                if (! app(WalkthroughTurn::class)->isRecordingTurn($activeTurn)) {
                    throw new ApiRequestRefused('Only the recording turn can send to the default branch.');
                }

                if ($request->method !== 'GET') {
                    throw new ApiRequestRefused('The default branch only gets GET requests in a recording.');
                }

                if (! $this->hasAnsweredSend($thread, $name, $app)) {
                    throw new ApiRequestRefused('Send this request to this branch first, then to the default branch.');
                }

                $baseFingerprint = 'base:' . $this->defaultBranchSha($thread);
            }

            app(ApiRequests::class)->sendForYak($thread, $request, $name, $expected, $turnId, $call->callId, $app, $isKept, array_values($shows), port: $port, fingerprintOverride: $baseFingerprint);
        } catch (ApiRequestRefused|InvalidArgumentException $exception) {
            return new YakToolResult(true, $exception->getMessage());
        }

        ExpireApiRequestToolCallJob::dispatch($thread->id, $call->callId)->delay(now()->addSeconds(ExpireApiRequestToolCallJob::DELAY_SECONDS))->afterCommit();

        return YakToolResult::pending();
    }

    /** A base send adds to a kept request of this branch that has an answer; it never makes a request. */
    private function hasAnsweredSend(Thread $thread, string $name, ?string $app): bool
    {
        return ThreadApiRequest::query()
            ->where(['thread_id' => $thread->id, 'app' => app(ApiRequests::class)->appNamed($thread, $app), 'created_by' => ApiRequestSender::Yak->value, 'name' => $name, 'is_kept' => true])
            ->whereIn('id', ThreadApiResponse::query()->notBaseBranch()->where('state', ApiResponseState::Answered->value)->select('thread_api_request_id'))
            ->exists();
    }

    /**
     * The commit of the default branch in the primary checkout, as the sandbox last fetched it. It is the fetched
     * `origin/<default>` ref, so it may differ from what the app on the second port runs if the sandbox fetched in between.
     *
     * @throws ApiRequestRefused when it cannot be read: nothing is guessed
     */
    private function defaultBranchSha(Thread $thread): string
    {
        $branch = Repository::query()->where('slug', $thread->repo)->value('default_branch');
        $directory = $thread->primaryRepository()->value('sandbox_path') ?? (string) config('yak.sandbox.workspace_path', '/workspace');

        if (! is_string($branch) || $branch === '') {
            throw new ApiRequestRefused('Yak could not find the default branch of this repository, so nothing was sent.');
        }

        try {
            $result = app(SandboxManager::class)->exec($thread, ['git', '-C', $directory, 'rev-parse', '--verify', '--end-of-options', "origin/{$branch}^{commit}"], timeout: 15);
        } catch (Throwable) {
            throw new ApiRequestRefused('Yak could not read the default branch in the sandbox, so nothing was sent.');
        }

        $sha = trim($result->output());

        if ($result->failed() || preg_match('/\A[0-9a-f]{40,64}\z/D', $sha) !== 1) {
            throw new ApiRequestRefused('Yak could not read the commit of the default branch, so nothing was sent.');
        }

        return $sha;
    }

    /**
     * @return list<array{name: mixed, value: mixed, isOn: true}>
     */
    private function rows(mixed $rows): array
    {
        if (! is_array($rows)) {
            throw new ApiRequestRefused('parameters and headers are lists of name and value.');
        }

        return array_map(fn (mixed $row): array => ['name' => is_array($row) ? ($row['name'] ?? null) : null, 'value' => is_array($row) ? ($row['value'] ?? '') : '', 'isOn' => true], array_values($rows));
    }

    /** `none` sends no key, no key given means the first one the app has, and a label that does not exist is refused with the ones that do. */
    private function keyLabel(Thread $thread, mixed $key, ?string $appName): ?string
    {
        if ($key === 'none') {
            return null;
        }

        $manifest = app(ThreadPreviewDevServer::class)->cachedManifest($thread);
        $labels = array_map(fn ($testKey): string => $testKey->label, $manifest?->app($appName)?->api->testKeys ?? []);

        if ($key === null || $key === '') {
            return $labels[0] ?? null;
        }

        if (! is_string($key)) {
            throw new ApiRequestRefused('key is a label or none.');
        }

        if ($manifest !== null && ! in_array($key, $labels, true)) {
            throw new ApiRequestRefused($labels === [] ? "This app has no test key named {$key}. Use key: none." : "This app has no test key named {$key}. Keys: " . implode(', ', $labels) . '.');
        }

        return $key;
    }
}
