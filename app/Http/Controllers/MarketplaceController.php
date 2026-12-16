<?php

namespace App\Http\Controllers;

use App\Http\Requests\Skills\AddMarketplaceRequest;
use App\Jobs\Settings\RunSkillActionJob;
use App\Models\ActionRun;
use App\Services\Remote\ActionRuns;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MarketplaceController extends Controller
{
    public function store(AddMarketplaceRequest $request): RedirectResponse
    {
        return $this->queue($request, 'marketplace-add', ['source' => $request->validated()['source']], null);
    }

    public function destroy(Request $request, string $name): RedirectResponse
    {
        return $this->queue($request, 'marketplace-remove', ['name' => $name], $name);
    }

    public function refresh(Request $request): RedirectResponse
    {
        return $this->queue($request, 'marketplace-refresh', [], null);
    }

    /**
     * @param  array<string, string|null>  $parameters
     */
    private function queue(Request $request, string $action, array $parameters, ?string $name): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        ActionRuns::startAndDispatch($user, RunSkillActionJob::runKind($action, $name), $user, fn (ActionRun $run) => RunSkillActionJob::dispatch($action, $parameters, $run->id));

        return back();
    }
}
