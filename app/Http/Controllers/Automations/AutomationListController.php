<?php

namespace App\Http\Controllers\Automations;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountPickerData;
use App\Http\Resources\AutomationRowData;
use App\Http\Resources\BuiltInAutomationData;
use App\Http\Resources\Redesign\ConnectionsPageData;
use App\Models\Automation;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\ConnectionToolKind;
use App\Services\ClaudeAccounts\ClaudeAccountResolver;
use App\Services\Connections\ConnectionAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Owner: list
 */
class AutomationListController extends Controller
{
    public function __construct(private readonly AutomationAccess $access) {}

    public function index(Request $request, ConnectionAccess $connectionAccess, ConnectionToolKind $toolKind): Response
    {
        $user = $this->user($request);
        $automations = $this->access->visibleTo(Automation::query()->whereNull('built_in'), $user)->with('createdBy:id,name')->orderByDesc('is_draft')->orderBy('name')->get();

        $repositories = Repository::query()->where('is_active', true)->selectable()->orderBy('slug')->get();

        return Inertia::render('Automations/Index', [
            'automations' => AutomationRowData::many($automations, $user),
            'builtIns' => BuiltInAutomationData::all($user),
            'picker' => AccountPickerData::forUser($user),
            'repositories' => $repositories->pluck('slug')->all(),
            'publicRepositories' => $repositories->filter(fn (Repository $repository): bool => $repository->isPublicOnGitHub() && ! $repository->isVisibilityUnknown())->pluck('slug')->values()->all(),
            'connections' => Connection::query()->where('is_active', true)->orderBy('name')->get()
                ->filter(fn (Connection $connection): bool => $connectionAccess->mayUse($user, $connection))
                ->map(fn (Connection $connection): array => [
                    'id' => $connection->id,
                    'name' => $connection->name,
                    'slug' => $connection->slug,
                    'tools' => collect($connection->tools)->map(fn (array $tool): array => ['name' => $tool['name'], 'description' => data_get($tool, 'description', ''), 'isRead' => $toolKind->isRead($connection, $tool['name'])])->values()->all(),
                ])->values()->all(),
            'teamAccountIds' => $this->teamAccountIds(),
            'people' => ConnectionsPageData::people(),
            'callUrl' => $request->session()->get('callUrl'),
        ]);
    }

    /**
     * The shared account that an automation for the team gets without a choice, for each repository and, under an empty
     * key, without one. Null where there is none.
     *
     * @return array<string, int|null>
     */
    private function teamAccountIds(): array
    {
        $repositories = Repository::query()->where('is_active', true)->selectable()->pluck('slug');
        $accounts = app(ClaudeAccountResolver::class)->preloaded(collect(), $repositories->concat([Repository::WORKSPACE_SLUG]));

        return $repositories->mapWithKeys(fn (string $slug): array => [$slug => $accounts->sharedAccountFor($slug)?->id])
            ->put('', $accounts->sharedAccountFor(Repository::WORKSPACE_SLUG)?->id)->all();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
