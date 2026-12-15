<?php

namespace App\Http\Resources;

use App\DataTransferObjects\ApiTestKeyConfig;
use App\DataTransferObjects\PreviewApp;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\User;
use App\Services\Datasets\DatasetAvailability;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\ThreadTurns;

/**
 * The API client of a thread as its panel reads it. The array shapes below are the source of truth for
 * `resources/js/types/api-requests.ts`. Nothing here reads a sandbox, and no answer holds a test key or the command
 * that makes one: keys are listed by label, placement and name only.
 *
 * `codeFingerprint` of a response is null when it is unknown; the panel compares it with `threadFingerprint` only
 * when both are set.
 *
 * @phpstan-type ApiPerson array{id: int, name: string}
 * @phpstan-type ApiRow array{name: string, value: string, isOn: bool}
 * @phpstan-type ApiResponseItem array{id: string, requestId: string, state: string, sentBy: string, sentByUser: ?ApiPerson, method: string, path: string, parameters: list<ApiRow>, headers: list<ApiRow>, body: string, keyLabel: ?string, expectedStatus: ?int, status: ?int, contentType: ?string, durationMs: ?int, bodyBytes: int, cutBytes: int, isBodyCut: bool, hasBody: bool, error: ?string, codeFingerprint: ?string, sentAt: ?string, finishedAt: ?string, createdAt: string}
 * @phpstan-type ApiRequestItem array{id: string, app: string, name: string, createdBy: string, createdByUser: ?ApiPerson, sourceRequestId: ?string, sourceName: ?string, createdAt: string, responses: list<ApiResponseItem>}
 */
final class ThreadApiRequestsData
{
    /**
     * @return array{threadFingerprint: ?string, isTurnRunning: bool, keys: list<array{label: string, placement: string, name: ?string}>, dataNotice: ?string, port: ?int, requests: list<ApiRequestItem>}
     */
    public static function for(Thread $thread, ?string $appName = null): array
    {
        $manifest = app(ThreadPreviewDevServer::class)->cachedManifest($thread);
        $app = $manifest?->app($appName);
        $requests = ThreadApiRequest::query()->where('thread_id', $thread->id)->with(['responses', 'source:id,public_id,name'])->orderByDesc('id')->get();
        $people = self::people($requests->flatMap(fn (ThreadApiRequest $request): array => [$request->created_by_user_id, ...$request->responses->pluck('sent_by_user_id')->all()])->all());

        return [
            'threadFingerprint' => $thread->code_fingerprint,
            'isTurnRunning' => ThreadTurns::runningTurn($thread) !== null,
            'keys' => self::keys($app),
            'dataNotice' => DatasetAvailability::forThread($thread)->message(),
            'port' => $app === null ? null : $manifest->portFor($app),
            'requests' => array_values($requests->map(fn (ThreadApiRequest $request): array => self::requestItem($request, $people))->all()),
        ];
    }

    /**
     * The row of one response, without its body.
     *
     * @return ApiResponseItem
     */
    public static function responseFor(ThreadApiResponse $response): array
    {
        return self::responseItem($response, (string) $response->request()->value('public_id'), self::people([$response->sent_by_user_id]));
    }

    /**
     * The body and the headers of one response.
     *
     * @return array{id: string, body: ?string, headers: list<array{name: string, value: string}>, contentType: ?string, bodyBytes: int, cutBytes: int, isBodyCut: bool}
     */
    public static function bodyFor(ThreadApiResponse $response): array
    {
        $headers = [];

        foreach (json_decode((string) $response->response_headers, true) ?: [] as $header) {
            if (is_array($header) && is_string($header['name'] ?? null) && is_string($header['value'] ?? null)) {
                $headers[] = ['name' => $header['name'], 'value' => $header['value']];
            }
        }

        return [
            'id' => $response->public_id,
            'body' => $response->response_body,
            'headers' => $headers,
            'contentType' => $response->content_type,
            'bodyBytes' => $response->body_bytes,
            'cutBytes' => $response->cut_bytes,
            'isBodyCut' => $response->is_body_cut,
        ];
    }

    /**
     * @return list<array{label: string, placement: string, name: ?string}>
     */
    private static function keys(?PreviewApp $app): array
    {
        if ($app === null || $app->api === null) {
            return [];
        }

        return array_map(
            fn (ApiTestKeyConfig $key): array => ['label' => $key->label, 'placement' => $key->placement, 'name' => $key->name],
            $app->api->testKeys,
        );
    }

    /**
     * @param  array<array-key, int|null>  $ids
     * @return array<int, ApiPerson>
     */
    private static function people(array $ids): array
    {
        $people = [];

        foreach (User::query()->whereKey(array_values(array_unique(array_filter($ids))))->get(['id', 'name']) as $user) {
            $people[$user->id] = ['id' => $user->id, 'name' => $user->name];
        }

        return $people;
    }

    /**
     * @param  array<int, ApiPerson>  $people
     * @return ApiRequestItem
     */
    private static function requestItem(ThreadApiRequest $request, array $people): array
    {
        return [
            'id' => $request->public_id,
            'app' => $request->app,
            'name' => $request->name,
            'createdBy' => $request->created_by->value,
            'createdByUser' => $request->created_by_user_id === null ? null : $people[$request->created_by_user_id] ?? null,
            'sourceRequestId' => $request->source?->public_id,
            'sourceName' => $request->source?->name,
            'createdAt' => $request->created_at->toIso8601String(),
            'responses' => array_values($request->responses->map(fn (ThreadApiResponse $response): array => self::responseItem($response, $request->public_id, $people))->all()),
        ];
    }

    /**
     * @param  array<int, ApiPerson>  $people
     * @return ApiResponseItem
     */
    private static function responseItem(ThreadApiResponse $response, string $requestId, array $people): array
    {
        return [
            'id' => $response->public_id,
            'requestId' => $requestId,
            'state' => $response->state->value,
            'sentBy' => $response->sent_by->value,
            'sentByUser' => $response->sent_by_user_id === null ? null : $people[$response->sent_by_user_id] ?? null,
            'method' => $response->method,
            'path' => $response->path,
            'parameters' => $response->parameters ?? [],
            'headers' => $response->headers ?? [],
            'body' => (string) $response->body,
            'keyLabel' => $response->key_label,
            'expectedStatus' => $response->expected_status,
            'status' => $response->status,
            'contentType' => $response->content_type,
            'durationMs' => $response->duration_ms,
            'bodyBytes' => $response->body_bytes,
            'cutBytes' => $response->cut_bytes,
            'isBodyCut' => $response->is_body_cut,
            'hasBody' => $response->response_body !== null,
            'error' => $response->error,
            'codeFingerprint' => $response->code_fingerprint,
            'sentAt' => $response->sent_at?->toIso8601String(),
            'finishedAt' => $response->finished_at?->toIso8601String(),
            'createdAt' => $response->created_at->toIso8601String(),
        ];
    }
}
