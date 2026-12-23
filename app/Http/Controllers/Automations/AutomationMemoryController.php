<?php

namespace App\Http\Controllers\Automations;

use App\Exceptions\AutomationMemoryConflict;
use App\Http\Concerns\AuthorizesAutomation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Automations\UpdateAutomationMemoryRequest;
use App\Models\Automation;
use App\Models\AutomationMemoryVersion;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationAccess;
use App\Services\Automations\AutomationMemory;
use App\Services\Automations\AutomationMemoryFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The memory of an automation for one repository: its versions, a person's edit and a restore.
 *
 * Owner: lifecycle
 *
 * @phpstan-type MemoryVersionShape array{id: int, number: int, content: string, runId: int|null, userId: int|null, by: string|null, note: string|null, createdAt: string|null}
 */
class AutomationMemoryController extends Controller
{
    use AuthorizesAutomation;

    public function __construct(private readonly AutomationMemory $memory) {}

    public function show(Request $request, Automation $automation, string $repository): JsonResponse
    {
        $user = $this->authorizeRead($request, $automation);
        $this->assertWorksIn($automation, $repository, $user);

        return response()->json($this->payload($automation, $repository));
    }

    public function update(UpdateAutomationMemoryRequest $request, Automation $automation, string $repository): JsonResponse
    {
        $user = $this->authorizeChange($request, $automation);
        $this->assertWorksIn($automation, $repository, $user);

        if ($this->memory->isLocked($automation, $repository)) {
            return response()->json(['message' => 'A run is working on this memory. Try again when it has finished.'], 423);
        }

        try {
            $this->memory->save($automation, $repository, (string) $request->validated('content'), user: $user, baseNumber: $request->integer('base_number'));
        } catch (AutomationMemoryConflict $conflict) {
            return response()->json(['message' => $conflict->getMessage(), 'current' => $conflict->current === null ? null : $this->version($conflict->current)], 409);
        }

        return response()->json($this->payload($automation, $repository));
    }

    public function restore(Request $request, Automation $automation, string $repository, AutomationMemoryVersion $memoryVersion): JsonResponse
    {
        $user = $this->authorizeChange($request, $automation);
        $this->assertWorksIn($automation, $repository, $user);
        abort_unless($memoryVersion->automation_id === $automation->id && $memoryVersion->repository === $repository, 404);

        if ($this->memory->isLocked($automation, $repository)) {
            return response()->json(['message' => 'A run is working on this memory. Try again when it has finished.'], 423);
        }

        $this->memory->restore($automation, $repository, $memoryVersion, $user);

        return response()->json($this->payload($automation, $repository));
    }

    /**
     * A repository the automation works in, or one it kept memory for, and the person can open.
     */
    private function assertWorksIn(Automation $automation, string $repository, User $user): void
    {
        $works = app(AutomationAccess::class)->mayOpenRepository($user, $repository) && (in_array($repository, [...($automation->repositories ?? []), $automation->repository ?? Repository::workspace()->slug], true)
            || $this->memory->current($automation, $repository) !== null);

        abort_unless($works, 404);
    }

    /**
     * @return array{repository: string, limit: int, isLocked: bool, isFrozen: bool, current: MemoryVersionShape|null, versions: list<MemoryVersionShape>}
     */
    private function payload(Automation $automation, string $repository): array
    {
        $versions = array_values($this->memory->history($automation, $repository)->map(fn (AutomationMemoryVersion $version): array => $this->version($version))->all());

        return [
            'repository' => $repository,
            'limit' => AutomationMemoryFile::MAX_CHARACTERS,
            'isLocked' => $this->memory->isLocked($automation, $repository),
            'isFrozen' => $this->memory->isFrozen($automation, $repository),
            'current' => $versions[0] ?? null,
            'versions' => $versions,
        ];
    }

    /**
     * @return MemoryVersionShape
     */
    private function version(AutomationMemoryVersion $version): array
    {
        return [
            'id' => $version->id,
            'number' => $version->number,
            'content' => $version->content,
            'runId' => $version->automation_run_id,
            'userId' => $version->created_by_user_id,
            'by' => $version->createdBy?->name,
            'note' => $version->note,
            'createdAt' => $version->created_at?->toIso8601String(),
        ];
    }
}
