<?php

namespace App\Http\Controllers;

use App\Http\Resources\UsageLimitsData;
use App\Models\User;
use App\Services\ClaudeAccounts\UsageBreakdown;
use App\Services\ClaudeAccounts\UsageHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class UsageLimitsController extends Controller
{
    public function __invoke(Request $request, UsageHistory $history, UsageBreakdown $breakdown): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('UsageLimits/Index', UsageLimitsData::for($user, $history) + [
            'usageDetail' => Inertia::optional(function () use ($request, $user, $breakdown): array {
                $detail = $request->validate([
                    'detail.account' => ['required', 'integer', Rule::in(UsageLimitsData::accounts($user)->modelKeys())],
                    'detail.group' => ['required', Rule::in(UsageBreakdown::GROUPS)],
                    'detail.days' => ['required', 'integer', Rule::in(UsageBreakdown::PERIODS)],
                    'detail.limit' => ['required', 'integer', 'min:1', 'max:' . UsageBreakdown::MAX_ITEMS],
                ])['detail'];

                return $breakdown->detail((int) $detail['account'], $detail['group'], (int) $detail['days'], (int) $detail['limit'], CarbonImmutable::now(), $user);
            }),
        ]);
    }
}
