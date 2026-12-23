<?php

namespace App\Http\Controllers\Settings;

use App\Actions\CoverSharedAccount;
use App\Actions\RequestPullRequestReview;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\SaveClaudeAccountRouteRequest;
use App\Http\Requests\Settings\SaveFallbackAccountRequest;
use App\Jobs\ContinueOnFallbackAccountJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\Repository;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Services\ClaudeAccounts\FallbackAccounts;
use App\Services\ClaudeAccounts\StoppedReviews;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ClaudeAccountRouteController extends Controller
{
    public function update(SaveClaudeAccountRouteRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($request, $user): void {
            foreach ($request->validated('routes') as ['repo' => $repo, 'work' => $work, 'claude_account_id' => $accountId]) {
                if ($work === SaveClaudeAccountRouteRequest::THREADS) {
                    $this->routeThreads($user, $repo, $accountId);
                } elseif ($accountId === null) {
                    ClaudeAccountRoute::query()->where('repo', $repo)->where('work', $work)->delete();
                } else {
                    ClaudeAccountRoute::query()->updateOrCreate(['repo' => $repo, 'work' => $work], ['claude_account_id' => $accountId]);
                }
            }
        });

        return back();
    }

    public function fallback(SaveFallbackAccountRequest $request, FallbackAccounts $fallbacks): RedirectResponse
    {
        $accountId = $request->validated('account_id');

        $fallbacks->choose($accountId === null ? null : ClaudeAccount::query()->findOrFail((int) $accountId));

        return back();
    }

    /**
     * Lets a shared account run the team work of an account until that account's limit resets: the fallback account
     * when it can take it, else the default shared account for a person's own.
     */
    public function standIn(Request $request, ClaudeAccount $account, CoverSharedAccount $covers, FallbackAccounts $fallbacks): RedirectResponse
    {
        Gate::authorize('manage', $account);
        $fallback = $fallbacks->current();
        $isFallback = $fallback !== null && $fallbacks->canTake($account, $fallback);
        $shared = $isFallback ? $fallback : ClaudeAccount::globalSystemAccount();

        abort_unless($shared !== null && $covers->canStandIn($shared, $account) && $covers->start($account, $shared), 409);

        if ($isFallback) {
            ContinueOnFallbackAccountJob::dispatch($account->id);
        }

        return back();
    }

    public function endStandIn(ClaudeAccount $account, CoverSharedAccount $covers): RedirectResponse
    {
        Gate::authorize('manage', $account);
        $covers->stop($account);

        return back();
    }

    public function runStoppedReviews(Request $request, ClaudeAccount $account, StoppedReviews $stoppedReviews, RequestPullRequestReview $requestReview): RedirectResponse
    {
        Gate::authorize('manage', $account);

        foreach ($stoppedReviews->on($account) as $review) {
            $repository = Repository::query()->where('slug', $review['repo'])->where('is_active', true)->first();

            if ($repository !== null) {
                $requestReview($repository, $review['number'], $request->user());
            }
        }

        return back();
    }

    private function routeThreads(User $user, string $repo, ?int $accountId): void
    {
        if ($repo === ClaudeAccountRoute::ALL_REPOSITORIES) {
            $account = $accountId === null ? null : ClaudeAccount::query()->find($accountId);

            // The shared account is what a person without a default of their own gets.
            $account === null || $account->isSystem()
                ? ClaudeAccount::query()->where('owner_user_id', $user->id)->update(['is_default' => false])
                : $account->markDefaultFor($user);

            return;
        }

        $setting = UserRepositorySetting::query()->firstOrNew(['user_id' => $user->id, 'repo' => $repo]);
        $setting->fill(['claude_account_id' => $accountId]);

        $accountId === null && $setting->model === null && $setting->effort === null ? $setting->delete() : $setting->save();
    }
}
