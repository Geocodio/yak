<?php

namespace App\Http\Controllers\Settings;

use App\Enums\ClaudeAccountKind;
use App\Enums\ClaudeAccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\RotateClaudeAccountRequest;
use App\Http\Requests\Settings\StoreClaudeAccountRequest;
use App\Http\Requests\Settings\UpdateClaudeAccountRequest;
use App\Http\Resources\AskSetupData;
use App\Http\Resources\AwakeShareData;
use App\Http\Resources\ClaudeAccountData;
use App\Http\Resources\ClaudeAccountRoutesData;
use App\Jobs\Settings\DeleteClaudeAccountJob;
use App\Jobs\Settings\ValidateClaudeAccountJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Remote\ActionRuns;
use App\Support\Docs;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ClaudeAccountController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', ClaudeAccount::class);

        $canManageYakAccounts = $request->user()?->can('create', [ClaudeAccount::class, true]) ?? false;

        return Inertia::render('Settings/ClaudeAccounts', [
            'accounts' => Inertia::defer(fn () => $this->present(ClaudeAccount::query()->where('owner_user_id', $request->user()?->id)), 'accounts'),
            'yakAccounts' => Inertia::defer(fn () => $this->present(ClaudeAccount::query()->whereNull('owner_user_id')), 'accounts'),
            'routing' => Inertia::defer(fn (): array => ClaudeAccountRoutesData::for($request->user() ?? abort(401)), 'accounts'),
            // Only while Ask Yak is on: the account this person picked for it, and the one its next question runs on.
            ...(config('yak.ask.enabled') ? ['conversation' => Inertia::defer(fn (): array => AskSetupData::account($request->user() ?? abort(401)), 'accounts')] : []),
            'canManageYakAccounts' => $canManageYakAccounts,
            'awakeShare' => $canManageYakAccounts ? AwakeShareData::forAdmin() : null,
            'models' => app(ClaudeModelCatalog::class)->families(),
            'docsUrl' => Docs::url('accounts'),
        ]);
    }

    public function store(StoreClaudeAccountRequest $request): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        $kind = ClaudeAccountKind::from($request->string('kind')->toString());
        $isSystem = $request->boolean('is_system');

        $account = ClaudeAccount::query()->create([
            'owner_user_id' => $isSystem ? null : $user->id,
            'name' => $request->string('name')->toString(),
            'kind' => $kind,
            'secret' => $request->string('secret')->toString(),
            'default_model' => $request->input('default_model'),
            'default_effort' => $request->input('default_effort'),
            ...$request->safe()->only(['icon', 'color']),
            'status' => ClaudeAccountStatus::Checking,
            'validated_at' => null,
            'expires_at' => $this->expiryFor($request, $kind),
        ]);

        ActionRuns::startAndDispatch($user, ValidateClaudeAccountJob::runKind($account), $user, fn (ActionRun $run) => ValidateClaudeAccountJob::dispatch($account->id, $run->id, $request->boolean('make_default')));

        return redirect()->route('settings.claude-accounts')
            ->with('success', 'Account added. Yak is checking the key.')
            ->with('claudeAccountRunKind', ValidateClaudeAccountJob::runKind($account));
    }

    public function rotate(RotateClaudeAccountRequest $request, ClaudeAccount $account): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        ActionRuns::startAndDispatch($user, ValidateClaudeAccountJob::runKind($account), $user, fn (ActionRun $run) => ValidateClaudeAccountJob::dispatch(
            $account->id,
            $run->id,
            replacementSecret: $request->string('secret')->toString(),
            replacementExpiresAt: $this->expiryFor($request, $account->kind)?->toIso8601String(),
        ));

        return redirect()->route('settings.claude-accounts')
            ->with('success', 'Yak is checking the new secret.')
            ->with('claudeAccountRunKind', ValidateClaudeAccountJob::runKind($account));
    }

    public function update(UpdateClaudeAccountRequest $request, ClaudeAccount $account): RedirectResponse
    {
        $account->update($request->safe()->except('is_default'));

        if ($request->has('is_default')) {
            $request->boolean('is_default')
                ? $account->markDefaultFor($account->owner)
                : $account->update(['is_default' => false]);
        }

        return redirect()->route('settings.claude-accounts');
    }

    public function destroy(Request $request, ClaudeAccount $account): RedirectResponse
    {
        Gate::authorize('manage', $account);

        $user = $request->user() ?? abort(401);
        ActionRuns::startAndDispatch($user, DeleteClaudeAccountJob::runKind($account), $user, fn (ActionRun $run) => DeleteClaudeAccountJob::dispatch($account->id, $run->id));

        return redirect()->route('settings.claude-accounts');
    }

    private function expiryFor(Request $request, ClaudeAccountKind $kind): ?CarbonImmutable
    {
        if ($request->filled('expires_at')) {
            return CarbonImmutable::parse($request->string('expires_at')->toString());
        }

        return $kind === ClaudeAccountKind::SetupToken ? now()->addYear()->toImmutable() : null;
    }

    /**
     * @param  Builder<ClaudeAccount>  $query
     * @return list<array<string, mixed>>
     */
    private function present($query): array
    {
        return array_values($query->listed()->orderBy('name')->get()->map(fn (ClaudeAccount $account): array => ClaudeAccountData::from($account))->all());
    }
}
