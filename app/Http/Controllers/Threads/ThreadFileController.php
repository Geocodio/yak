<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\Files\SandboxUnavailable;
use App\Enums\DiffFileStatus;
use App\Enums\FileScope;
use App\Enums\RunnerState;
use App\Enums\ThreadLockHolder;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\SaveThreadFileRequest;
use App\Http\Resources\ThreadDiffData;
use App\Models\Thread;
use App\Services\Ssh\SshAccess;
use App\Services\Threads\Files\FileSaver;
use App\Services\Threads\Files\HumanEditNotes;
use App\Services\Threads\Files\SandboxFileAvailability;
use App\Services\Threads\Files\SandboxFiles;
use App\Services\Threads\Files\SandboxPath;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ThreadFileController extends Controller
{
    public function __construct(private readonly SandboxFiles $files, private readonly ThreadSandbox $sandbox, private readonly SandboxFileAvailability $availability) {}

    public function tree(Request $request, Thread $thread): JsonResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        $scope = $this->scope($request);
        $repo = $this->repo($request, $thread);

        if ($scope === FileScope::Sandbox) {
            abort_unless(Gate::allows('drive', $thread), 403);
            app(SshAccess::class)->assertNoShellLock($request->user(), $thread);
        }

        if ($unavailable = $this->unavailable($thread)) {
            return $unavailable;
        }

        $directory = (string) $request->query('path', '');
        $entries = $this->files->listFolder($thread, $scope, $directory, $repo)->entries;
        $this->sandbox->markSessionOpen($thread);

        $changedPaths = [];
        $addedPaths = [];

        foreach (ThreadDiffData::build($thread)['diff']['files'] ?? [] as $file) {
            if ($file['repo'] === ($repo ?? $thread->repo)) {
                $changedPaths[] = $file['path'];

                if ($file['status'] === DiffFileStatus::Added->value) {
                    $addedPaths[] = $file['path'];
                }
            }
        }

        return response()->json([
            'state' => 'ready',
            'entries' => array_map(fn ($entry) => $entry->toArray(), $entries),
            'root' => SandboxPath::resolveDirectory($thread, $scope, $directory, $repo),
            'changedPaths' => $scope === FileScope::Repository ? $changedPaths : [],
            'addedPaths' => $scope === FileScope::Repository ? $addedPaths : [],
        ]);
    }

    public function show(Request $request, Thread $thread): JsonResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        $scope = $this->scope($request);
        $repo = $this->repo($request, $thread);

        if ($scope === FileScope::Sandbox) {
            abort_unless(Gate::allows('drive', $thread), 403);
            app(SshAccess::class)->assertNoShellLock($request->user(), $thread);
        }

        if ($unavailable = $this->unavailable($thread)) {
            return $unavailable;
        }

        $path = (string) $request->query('path', '');
        $file = $this->files->read($thread, $scope, $path, $repo);
        $this->sandbox->markSessionOpen($thread);

        $canEdit = Gate::allows('drive', $thread)
            && ! $file->isTooLarge
            && ! $file->isBinary
            && ($repo === null || $repo === $thread->repo)
            && SandboxPath::isWritable(SandboxPath::resolve($thread, $scope, $path, $repo));

        return response()->json([...$file->toArray(), 'state' => 'ready', 'canEdit' => $canEdit]);
    }

    public function update(SaveThreadFileRequest $request, Thread $thread, FileSaver $saver, HumanEditNotes $notes): JsonResponse
    {
        if ($unavailable = $this->unavailable($thread)) {
            return $unavailable;
        }

        $user = $request->user() ?? abort(401);
        $scope = FileScope::from($request->string('scope')->toString());
        $path = $request->string('path')->toString();

        try {
            $outcome = $saver->save(
                $thread,
                $user,
                $scope,
                $path,
                (string) $request->input('content'),
                $request->string('base_sha256')->toString(),
                $request->boolean('overwrite'),
            );
        } catch (ThreadActionRefused $refused) {
            if ($refused->errorCode !== ThreadActionRefused::THREAD_CLOSED) {
                throw $refused;
            }

            return response()->json(['state' => 'closed', 'message' => $refused->getMessage()], 409);
        }

        if (! $outcome->saved || $outcome->written === null) {
            return response()->json($outcome->toArray(), 409);
        }

        if (! $outcome->unchanged) {
            $notes->record($thread, $user, SandboxPath::resolve($thread, $scope, $path), $outcome->written->sha256);
        }

        $this->sandbox->markSessionOpen($thread);

        $thread->refresh();

        return response()->json([
            ...$outcome->toArray(),
            'working' => $thread->runner_state === RunnerState::Busy || $thread->lock_holder !== ThreadLockHolder::None,
        ]);
    }

    private function scope(Request $request): FileScope
    {
        $validated = $request->validate(['scope' => ['required', Rule::enum(FileScope::class)]]);

        return FileScope::from($validated['scope']);
    }

    /** The repository the request names, checked against the thread's own; null means the primary one. */
    private function repo(Request $request, Thread $thread): ?string
    {
        $repo = $request->query('repo');

        if (! is_string($repo) || $repo === '') {
            return null;
        }

        abort_unless($thread->repositories()->where('repo', $repo)->exists(), 404);

        return $repo;
    }

    /** A 409 `{state}` answer when the sandbox cannot serve files right now; null when it can. */
    private function unavailable(Thread $thread): ?JsonResponse
    {
        $user = request()->user() ?? abort(401);
        $unavailable = $this->availability->check($thread, $user);

        if ($unavailable === null) {
            return null;
        }

        $body = $unavailable->webBody();

        if ($unavailable->state === SandboxUnavailable::DESTROYED) {
            $body['canRestore'] = $thread->hasRepository() && Gate::allows('drive', $thread);
        }

        return response()->json($body, 409);
    }
}
