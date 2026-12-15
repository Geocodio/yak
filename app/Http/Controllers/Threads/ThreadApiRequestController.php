<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\ApiRequestInput;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ApiRequestRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\SendApiRequestRequest;
use App\Http\Resources\ThreadApiRequestsData;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiTestKey;
use App\Services\Threads\Api\OpenApiEndpoints;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class ThreadApiRequestController extends Controller
{
    public function index(Request $request, Thread $thread): JsonResponse
    {
        return response()->json(ThreadApiRequestsData::for($thread, $this->appName($request)));
    }

    /** Which of the given request ids are not kept requests of this thread: the cards in the conversation mark those lines as deleted. */
    public function missing(Request $request, Thread $thread): JsonResponse
    {
        $ids = array_values(array_filter(array_slice((array) $request->query('ids', []), 0, 200), 'is_string'));
        $found = ThreadApiRequest::query()->where('thread_id', $thread->id)->where('is_kept', true)->whereIn('public_id', $ids)->pluck('public_id')->all();

        return response()->json(['missing' => array_values(array_diff($ids, $found))]);
    }

    public function store(SendApiRequestRequest $request, Thread $thread, ApiRequests $requests): JsonResponse
    {
        $existing = $request->validated('requestId') === null
            ? null
            : ThreadApiRequest::query()->where('thread_id', $thread->id)->where('public_id', $request->validated('requestId'))->where('is_kept', true)->first();

        try {
            $input = ApiRequestInput::fromArray([
                'method' => $request->validated('method'),
                'path' => $request->validated('path'),
                'parameters' => $request->validated('parameters') ?? [],
                'headers' => $request->validated('headers') ?? [],
                'body' => $request->validated('body') ?? '',
                'keyLabel' => $request->validated('keyLabel'),
            ]);

            $response = $requests->send($thread, $input, $request->user(), (string) $request->validated('clientKey'), $existing, null, $request->validated('app'));
        } catch (ApiRequestRefused $exception) {
            throw ValidationException::withMessages(['request' => $exception->getMessage()]);
        }

        return response()->json(ThreadApiRequestsData::responseFor($response), 201);
    }

    /** The exact parameters, headers and body of the newest send of a request, or of `?response=` for an older one. */
    public function show(Request $request, Thread $thread, ThreadApiRequest $apiRequest): JsonResponse
    {
        $responseId = $request->query('response');

        return response()->json(ThreadApiRequestsData::requestFor($apiRequest, is_string($responseId) && $responseId !== '' ? $responseId : null));
    }

    public function update(Request $request, Thread $thread, ThreadApiRequest $apiRequest, ApiRequests $requests): JsonResponse
    {
        $name = $request->validate(['name' => ['required', 'string', 'max:200']])['name'];

        $requests->rename($apiRequest, $name);

        return response()->json(['id' => $apiRequest->public_id, 'name' => $apiRequest->refresh()->name]);
    }

    public function destroy(Thread $thread, ThreadApiRequest $apiRequest, ApiRequests $requests): Response
    {
        $requests->delete($apiRequest);

        return response()->noContent();
    }

    /** Never wakes the sandbox: a sandbox that is not running answers `asleep`. */
    public function endpoints(Request $request, Thread $thread, OpenApiEndpoints $endpoints): JsonResponse
    {
        return response()->json($endpoints->for($thread, $this->appName($request)));
    }

    /** Deletes the stored test keys so the next send makes new ones. The sandbox is not woken for it. */
    public function resetKeys(Thread $thread, ApiTestKey $keys): JsonResponse
    {
        $thread->refresh();

        if ($thread->owner_side === ThreadOwnerSide::Device || $thread->sandbox_state !== ThreadSandboxState::Running) {
            throw ValidationException::withMessages(['request' => 'The sandbox is asleep. Send a request to wake it, then make new keys.']);
        }

        try {
            $keys->forgetAll($thread);
        } catch (Throwable $exception) {
            Log::warning('Stored test keys could not be deleted.', ['exception' => $exception::class, 'threadId' => $thread->id]);

            throw ValidationException::withMessages(['request' => 'Yak could not delete the stored keys. Try again.']);
        }

        return response()->json(['ok' => true]);
    }

    private function appName(Request $request): ?string
    {
        $app = $request->query('app');

        return is_string($app) && $app !== '' ? $app : null;
    }
}
