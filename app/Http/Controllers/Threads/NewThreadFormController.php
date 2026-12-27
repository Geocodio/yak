<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Resources\NewThreadData;
use App\Models\LinearOauthConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The data of the new-thread dialog on its own, so the browser can read it ahead without the props of the page it is on. */
class NewThreadFormController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([...NewThreadData::for($request->user()), 'hasLinear' => LinearOauthConnection::active() !== null]);
    }
}
