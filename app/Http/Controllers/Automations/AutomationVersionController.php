<?php

namespace App\Http\Controllers\Automations;

use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Models\Automation;
use App\Models\AutomationVersion;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationVersions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AutomationVersionController extends Controller
{
    use AuthorizesAutomation;

    private const int LIMIT = 100;

    /**
     * The newest versions first, each with what it changed from the one before.
     */
    public function index(Request $request, Automation $automation, AutomationVersions $versions, AutomationAccess $access): JsonResponse
    {
        $viewer = $this->authorizeRead($request, $automation);
        $rows = $automation->versions()->with(['createdBy', 'sourceRun.thread'])->orderByDesc('number')->limit(self::LIMIT + 1)->get()->values()
            // The diff names whatever changed, so the hidden repositories leave the cards first.
            ->each(fn (AutomationVersion $version) => $version->setAttribute('card', $access->openCard($version->card, $viewer)));

        return response()->json([
            'versions' => $rows->take(self::LIMIT)->map(fn (AutomationVersion $version, int $index): array => [
                'id' => $version->id,
                'number' => $version->number,
                'author' => $version->createdBy?->name,
                'note' => $access->openNote($version, $viewer),
                'created_at' => $version->created_at?->toIso8601String(),
                'source_run_id' => $version->source_run_id,
                'is_current' => $version->id === $automation->current_version_id,
                'diff' => isset($rows[$index + 1]) ? $versions->diff($rows[$index + 1], $version) : null,
            ])->all(),
        ]);
    }

    public function restore(Request $request, Automation $automation, AutomationVersion $version, AutomationVersions $versions): RedirectResponse
    {
        $user = $this->authorizeChange($request, $automation);
        abort_unless($version->automation_id === $automation->id, 404);
        $versions->restore($automation, $version, $user);

        return back()->with('success', 'Restored version ' . $version->number . '.');
    }
}
