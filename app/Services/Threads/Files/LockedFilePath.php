<?php

namespace App\Services\Threads\Files;

use App\Support\ClientApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A folder the file browser never opens: it holds sign-ins or process secrets. The answer is the same for the web and
 * the client APIs: the code `locked`, a title and a plain reason.
 */
class LockedFilePath extends InvalidFilePath
{
    public const CODE = 'locked';

    public const TITLE = "This folder can't be opened";

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function render(Request $request): ?JsonResponse
    {
        if (ClientApi::for($request) !== null) {
            return response()->json(['error' => self::CODE, 'message' => $this->reason, 'details' => ['title' => self::TITLE]], 403);
        }

        return response()->json(['state' => self::CODE, 'title' => self::TITLE, 'message' => $this->reason], 403);
    }
}
