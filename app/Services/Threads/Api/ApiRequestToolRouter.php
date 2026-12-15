<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\ApiRequestInput;
use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ApiRequestSender;
use App\Enums\ThreadOwnerSide;
use App\Exceptions\ApiRequestRefused;
use App\Jobs\Threads\ExpireApiRequestToolCallJob;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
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
    public const KEPT_PER_TURN = 5;

    public const MAXIMUM_SHOWN_PATHS = 3;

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

        if (! is_array($shows) || count($shows) > self::MAXIMUM_SHOWN_PATHS || array_filter($shows, fn (mixed $path): bool => ! is_string($path) || $path === '') !== []) {
            return new YakToolResult(true, 'shows takes at most ' . self::MAXIMUM_SHOWN_PATHS . ' paths into the JSON answer, such as results.0.formatted_address.');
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

            if ($isKept && $this->isOverTheLimit($thread, $turnId, $name, $app)) {
                return new YakToolResult(true, 'Keep at most ' . self::KEPT_PER_TURN . ' requests per turn. Use keep: false to explore.');
            }

            $response = app(ApiRequests::class)->sendForYak($thread, $request, $name, $expected, $turnId, $call->callId, $app, $isKept);
        } catch (ApiRequestRefused|InvalidArgumentException $exception) {
            return new YakToolResult(true, $exception->getMessage());
        }

        if ($shows !== []) {
            ThreadApiResponse::query()->whereKey($response->id)->update(['shown_paths' => json_encode(array_values($shows))]);
        }

        ExpireApiRequestToolCallJob::dispatch($thread->id, $call->callId)->delay(now()->addSeconds(ExpireApiRequestToolCallJob::SECONDS))->afterCommit();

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

    /** The kept requests of this turn, with the one that the call would add. A name that was already sent in the turn is not another one. */
    private function isOverTheLimit(Thread $thread, ?int $turnId, string $name, ?string $app): bool
    {
        if ($turnId === null) {
            return false;
        }

        $inTurn = ThreadApiRequest::query()
            ->where('thread_id', $thread->id)
            ->where('created_by', ApiRequestSender::Yak->value)
            ->where('is_kept', true)
            ->whereHas('responses', fn ($query) => $query->where('task_run_id', $turnId))
            ->get(['name', 'app']);

        $sameName = $inTurn->contains(fn (ThreadApiRequest $request): bool => $request->name === $name && $request->app === ($app ?? app(ThreadPreviewDevServer::class)->cachedManifest($thread)?->app(null)->name ?? 'default'));

        return ! $sameName && $inTurn->count() >= self::KEPT_PER_TURN;
    }
}
