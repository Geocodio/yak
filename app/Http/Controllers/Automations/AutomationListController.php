<?php

namespace App\Http\Controllers\Automations;

use App\Http\Controllers\Controller;
use App\Http\Resources\AutomationNeedsYouData;
use App\Http\Resources\AutomationRowData;
use App\Http\Resources\AutomationSetupRunData;
use App\Http\Resources\BuiltInAutomationData;
use App\Models\Automation;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner: list
 */
class AutomationListController extends Controller
{
    public function __construct(private readonly AutomationAccess $access) {}

    /**
     * Custom and built-in automations in one list. A built-in job that has no automation row yet comes from its own data.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $automations = $this->access->visibleTo(Automation::query(), $user)->with('createdBy:id,name')->orderByDesc('is_draft')->orderBy('name')->get();
        $migrated = $automations->pluck('built_in')->filter()->all();

        return Inertia::render('Automations/Index', [
            'automations' => AutomationRowData::many($automations, $user),
            'builtIns' => array_values(array_filter(BuiltInAutomationData::all($user), fn (array $row): bool => ! in_array($row['id'], $migrated, true))),
            'needsYou' => AutomationNeedsYouData::for($automations, $user),
            'settingUp' => AutomationSetupRunData::for($user),
            'hasRepositories' => Repository::query()->where('is_active', true)->selectable()->exists(),
            'callUrl' => $request->session()->get('callUrl'),
        ]);
    }
}
