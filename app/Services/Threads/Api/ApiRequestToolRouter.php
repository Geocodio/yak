<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\ApiRequestInput;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ThreadOwnerSide;
use App\Exceptions\ApiRequestRefused;
use App\Jobs\Threads\ExpireApiRequestToolCallJob;
use App\Models\Thread;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolRouter;
use InvalidArgumentException;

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
        $isKept = ($input['keep'] ?? true) !== false;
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

            $turnId = ThreadTurns::activeTurn($thread)?->id;

            app(ApiRequests::class)->sendForYak($thread, $request, $name, $expected, $turnId, $call->callId, $app, $isKept, array_values($shows));
        } catch (ApiRequestRefused|InvalidArgumentException $exception) {
            return new YakToolResult(true, $exception->getMessage());
        }

        ExpireApiRequestToolCallJob::dispatch($thread->id, $call->callId)->delay(now()->addSeconds(ExpireApiRequestToolCallJob::DELAY_SECONDS))->afterCommit();

        return YakToolResult::pending();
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
