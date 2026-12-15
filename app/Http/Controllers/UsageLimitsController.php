<?php

namespace App\Http\Controllers;

use App\Http\Resources\UsageLimitsData;
use App\Models\User;
use App\Services\ClaudeAccounts\UsageHistory;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class UsageLimitsController extends Controller
{
    public function __invoke(Request $request, UsageHistory $history): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('UsageLimits/Index', UsageLimitsData::for($user, $history));
    }
}
