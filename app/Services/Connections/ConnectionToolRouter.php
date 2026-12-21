<?php

namespace App\Services\Connections;

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Exceptions\ConnectionNeedsSignIn;
use App\Exceptions\ConnectionRefused;
use App\Jobs\Connections\CallConnectionJob;
use App\Jobs\Connections\ExpireConnectionCallJob;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Services\Threads\ActiveRequester;
use App\Services\Threads\ThreadPageRevision;
use App\Services\Threads\YakToolRouter;

/**
 * Serves the `connection_call` tool and passes every other tool to the router it wraps. The call is checked here and
 * made by a queued job, so the driver never waits for a remote server. The sensitive-data rule runs in the job: it
 * locks the root thread, and the driver holds the lock of this thread, so the root is never locked after a child.
 */
class ConnectionToolRouter implements YakToolRouter
{
    public function __construct(private readonly YakToolRouter $inner) {}

    public function handle(Thread $thread, YakToolCall $call): YakToolResult
    {
        return match ($call->tool) {
            'connection_call' => $this->call($thread, $call),
            default => $this->inner->handle($thread, $call),
        };
    }

    private function call(Thread $thread, YakToolCall $call): YakToolResult
    {
        $slug = $call->input['connection'] ?? null;
        $tool = $call->input['tool'] ?? null;
        $arguments = $call->input['arguments'] ?? [];

        if (! is_string($slug) || ! is_string($tool) || $tool === '' || ! is_array($arguments)) {
            return new YakToolResult(true, 'A connection call needs a connection, a tool and arguments.');
        }

        $person = app(ActiveRequester::class)->for($thread);
        $connection = Connection::query()->where('slug', $slug)->first();

        if ($connection === null) {
            return new YakToolResult(true, 'There is no connection called ' . $slug . '.');
        }

        if (! app(ConnectionAccess::class)->mayUse($person, $connection)) {
            return new YakToolResult(true, 'You may not use ' . $connection->name . ' in this turn.');
        }

        if (! app(ConnectionCaller::class)->isToolAllowed($connection, $tool)) {
            return new YakToolResult(true, 'The tool ' . $tool . ' of ' . $connection->name . ' is not allowed. Ask the person to allow it in Settings, Connections.');
        }

        try {
            app(ConnectionTokens::class)->assertReady($connection, $person);
        } catch (ConnectionNeedsSignIn $exception) {
            $this->askToSignIn($thread, $connection, $exception);

            return new YakToolResult(true, $exception->getMessage() . ' The thread shows a card. Tell the person, and try again later.');
        } catch (ConnectionRefused $exception) {
            return new YakToolResult(true, $exception->getMessage());
        }

        CallConnectionJob::dispatch($thread->id, $call->callId, $connection->id, $person?->id, $tool, $arguments)->afterCommit();
        ExpireConnectionCallJob::dispatch($thread->id, $call->callId, $connection->name)->delay(now()->addSeconds((int) config('yak.connections.call_wait_seconds')))->afterCommit();

        return YakToolResult::pending();
    }

    private function askToSignIn(Thread $thread, Connection $connection, ConnectionNeedsSignIn $exception): void
    {
        if ($exception->person === null) {
            return;
        }

        $request = ThreadConnectionRequest::query()->updateOrCreate(
            ['thread_id' => $thread->id, 'connection_id' => $connection->id, 'user_id' => $exception->person->id, 'kind' => 'sign_in', 'state' => 'open'],
            ['task_run_id' => $thread->runs()->max('id')],
        );

        if ($request->wasRecentlyCreated) {
            ThreadPageRevision::bump($thread->id);
        }
    }
}
