<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\ApproveThreadSecretRequest;
use App\Jobs\Threads\ContinueAfterDeclinedSecretJob;
use App\Jobs\Threads\GrantThreadSecretJob;
use App\Jobs\Threads\RemoveThreadSecretJob;
use App\Models\ActionRun;
use App\Models\OnePasswordVault;
use App\Models\Thread;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Models\User;
use App\Services\OnePassword\VaultReads;
use App\Services\Push\Widgets\WidgetReloads;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Secrets\SecretHosts;
use App\Services\Threads\Secrets\SecretValue;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ThreadSecretController extends Controller
{
    /**
     * The person shares a key. The page learns the outcome from the action run.
     */
    public function approve(ApproveThreadSecretRequest $request, Thread $thread, ThreadSecretRequest $secretRequest): RedirectResponse
    {
        $user = $this->answerer($request, $thread, $secretRequest);
        $input = $request->validated();
        // A request that says why Claude must see the key has no website to hide it for.
        $hosts = $secretRequest->hosts === [] ? [] : SecretHosts::clean($input['hosts']);

        if ($secretRequest->hosts !== [] && $hosts === []) {
            throw ValidationException::withMessages(['hosts' => 'Name at least one website that the key may go to.']);
        }

        $also = array_filter(array_map(trim(...), array_map(strval(...), array_intersect_key($input['also'] ?? [], array_flip($secretRequest->also)))), fn (string $text): bool => $text !== '');
        $approval = ['source' => $input['source'], 'hosts' => $hosts, 'audience' => $input['audience'], 'also' => $also];

        if ($input['source'] === 'paste') {
            $value = SecretValue::clean((string) $input['value']);
            $problem = SecretValue::problem($value, $hosts !== []);

            if ($problem !== null) {
                throw ValidationException::withMessages(['value' => $problem]);
            }

            $approval += ['value' => $value];
        } else {
            $approval += ['item_id' => $input['item_id'], 'field_id' => $input['field_id']];
        }

        ActionRuns::startAndDispatch($thread, $secretRequest->runKind(), $user, function (ActionRun $run) use ($secretRequest, $approval): void {
            $secretRequest->forceFill(['approval' => $approval])->save();
            GrantThreadSecretJob::dispatch($run->id, $secretRequest->id);
        });

        return back();
    }

    public function decline(Request $request, Thread $thread, ThreadSecretRequest $secretRequest): RedirectResponse
    {
        $this->answerer($request, $thread, $secretRequest);

        if (ThreadSecretRequest::query()->whereKey($secretRequest->id)->where('state', 'open')->update(['state' => 'declined', 'approval' => null]) === 1) {
            RemoteAudience::forThread($thread)->notify();
            // The update above fires no model event.
            app(WidgetReloads::class)->somethingChanged();
            ContinueAfterDeclinedSecretJob::dispatch($secretRequest->id);
        }

        return back();
    }

    /**
     * The person picks another item of their vault, or has Yak read the vault again.
     */
    public function look(Request $request, Thread $thread, ThreadSecretRequest $secretRequest): RedirectResponse
    {
        $user = $this->answerer($request, $thread, $secretRequest);
        $itemId = $request->validate(['item_id' => ['nullable', 'string', 'regex:/^[a-z0-9]{1,64}$/i']])['item_id'] ?? null;

        if ($itemId !== null) {
            $secretRequest->forceFill(['chosen_item_id' => $itemId])->save();
        } elseif (($vault = OnePasswordVault::query()->where('user_id', $user->id)->first()) !== null) {
            VaultReads::lookAgain($vault);
        }

        return back();
    }

    /**
     * The person who shared a key takes it back, and so can the owner of the thread.
     */
    public function destroy(Request $request, Thread $thread, ThreadSecret $secret, ThreadSecrets $secrets, ThreadAccess $access): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        abort_unless($secret->root_thread_id === ThreadSecrets::rootId($thread) && Gate::allows('view', $thread), 404);
        abort_unless($secret->user_id === $user->id || $access->isOwner($user, $thread->rootThread()), 403);

        if ($secret->ended_at === null) {
            $secrets->end($secret, $user);
            RemoteAudience::forThread($thread)->notify();
            RemoveThreadSecretJob::dispatch($secret->root_thread_id);
        }

        return back();
    }

    private function answerer(Request $request, Thread $thread, ThreadSecretRequest $card): User
    {
        $user = $request->user() ?? abort(401);
        abort_unless($card->thread_id === $thread->id && Gate::allows('view', $thread), 404);
        abort_unless($card->user_id === $user->id && app(ThreadAccess::class)->canDrive($user, $thread), 403);
        abort_unless($card->state === 'open' && $thread->isOpen(), 409, 'This request is answered already.');

        return $user;
    }
}
