<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Resources\ThreadApiRequestsData;
use App\Models\Thread;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequests;
use Illuminate\Http\JsonResponse;

class ThreadApiResponseController extends Controller
{
    public function show(Thread $thread, ThreadApiResponse $apiResponse): JsonResponse
    {
        return response()->json(ThreadApiRequestsData::bodyFor($apiResponse));
    }

    /** A response that already ended is left as it is. */
    public function cancel(Thread $thread, ThreadApiResponse $apiResponse, ApiRequests $requests): JsonResponse
    {
        $requests->cancel($apiResponse);

        return response()->json(ThreadApiRequestsData::responseFor($apiResponse->refresh()));
    }
}
