<?php

namespace App\Mcp\Tools;

use App\DataTransferObjects\RefreshResult;
use App\Enums\ThreadSandboxState;
use App\Jobs\Threads\RefreshThreadSandboxJob;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ActionRun;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\RefreshTriggers;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Throwable;

#[Name('request_refresh')]
#[Description('Ask Yak to refresh this sandbox environment, or the sandbox of another thread you name.')]
class RequestRefresh extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'thread' => $schema->string(),
            'reason' => $schema->string(),
        ];
    }

    private const int MAX_BYTES = 20000;

    public function __construct(private readonly RefreshTriggers $refresh) {}

    /**
     * Runs the refresh commands the changed files call for, with build credentials in the exec environment only.
     */
    protected function run(Request $request, ToolCaller $caller): Response
    {
        $reference = $request->get('thread');

        if (is_string($reference) && $reference !== '' && $caller->thread?->public_id !== $reference) {
            return $this->refreshOtherThread($caller, $reference);
        }

        $thread = $caller->requireThread($this->name());

        try {
            $results = $this->refresh->run($thread);

            if ($results === []) {
                return Response::text('Nothing to refresh.');
            }

            $text = implode("\n\n", array_map(
                fn (RefreshResult $result): string => "$ {$result->command}\nexit {$result->exitCode}\n{$result->output}",
                $results,
            ));

            $secrets = array_filter($this->refresh->storedCredentials($thread), fn (string $value): bool => $value !== '');
            $text = str_replace($secrets, '[redacted]', $text);
            $text = (string) preg_replace('#(://)[^/@\s]+@#', '$1[redacted]@', $text);
            $text = mb_strcut($text, 0, self::MAX_BYTES);

            return end($results)->succeeded() ? Response::text($text) : Response::error($text);
        } catch (Throwable $exception) {
            Log::warning('request_refresh failed', ['thread' => $thread->id, 'error' => $exception::class]);

            return Response::error('The refresh could not run.');
        }
    }

    /**
     * Another thread's sandbox is refreshed by a queued job, so the call never waits on the sandbox.
     */
    private function refreshOtherThread(ToolCaller $caller, string $reference): Response
    {
        $person = $caller->requirePerson();
        $target = ThreadTarget::drive($caller, $reference);

        if ($caller->thread?->hasPublicRepoLimits()) {
            throw new ToolRefused('This thread may not ask for work in another thread.');
        }

        if ($target->sandbox_state !== ThreadSandboxState::Running) {
            throw new ToolRefused('That thread has no running sandbox. Ask for a preview first, or wait until it runs.');
        }

        if (ThreadTurns::activeTurn($target) !== null) {
            throw new ToolRefused('A turn is running in that thread. Try again when it has finished.');
        }

        $run = ActionRuns::startAndDispatch($target, RefreshThreadSandboxJob::KIND, $person, fn (ActionRun $run) => RefreshThreadSandboxJob::dispatch($run->id, $target->id));
        if ($run->wasRecentlyCreated) {
            ToolAttribution::record($caller, $target, 'refresh.requested');
        }

        return Response::text($run->wasRecentlyCreated ? 'Queued. Yak refreshes the sandbox in the background.' : 'A refresh of that sandbox is already queued.');
    }
}
