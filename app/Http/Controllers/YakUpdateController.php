<?php

namespace App\Http\Controllers;

use App\Services\DeployDrain;
use Illuminate\Http\JsonResponse;

/**
 * Whether Yak is updating, for the strip a page keeps fresh without reloading itself.
 */
class YakUpdateController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['update' => DeployDrain::forPage()]);
    }
}
