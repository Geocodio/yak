<?php

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

/**
 * Assert that a Slack thread reply was sent.
 *
 * @param  string|null  $channel  Expected channel ID (null to skip check)
 * @param  string|null  $threadTs  Expected thread timestamp (null to skip check)
 * @param  string|null  $textContains  Expected text/blocks substring (null to skip check).
 *                                     Searches the `text` fallback field AND the JSON-encoded
 *                                     `blocks` payload, so it matches either a plain-text
 *                                     fallback or a Block Kit button URL / section content.
 */
function assertSlackThreadReply(?string $channel = null, ?string $threadTs = null, ?string $textContains = null): void
{
    Http::assertSent(function ($request) use ($channel, $threadTs, $textContains) {
        if (! str_contains($request->url(), 'slack.com/api/chat.postMessage')) {
            return false;
        }

        if ($channel !== null && $request['channel'] !== $channel) {
            return false;
        }

        if ($threadTs !== null && $request['thread_ts'] !== $threadTs) {
            return false;
        }

        if ($textContains !== null) {
            $haystack = (string) ($request['text'] ?? '');
            if (isset($request['blocks'])) {
                $haystack .= ' ' . json_encode($request['blocks'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if (! str_contains($haystack, $textContains)) {
                return false;
            }
        }

        return true;
    });
}

/**
 * Assert that a Linear agent activity was posted via the
 * agentActivityCreate GraphQL mutation.
 *
 * @param  string|null  $bodyContains  Expected activity body substring (null to skip check)
 */
function assertLinearActivity(?string $bodyContains = null): void
{
    Http::assertSent(function ($request) use ($bodyContains) {
        if (! str_contains($request->url(), 'api.linear.app/graphql')) {
            return false;
        }

        if (! str_contains($request['query'], 'agentActivityCreate')) {
            return false;
        }

        if ($bodyContains !== null && ! str_contains($request['variables']['input']['content']['body'] ?? '', $bodyContains)) {
            return false;
        }

        return true;
    });
}

/**
 * Assert that a Linear issue state was updated via GraphQL.
 *
 * @param  string|null  $stateId  Expected state ID (null to skip check)
 */
function assertLinearStateUpdate(?string $stateId = null): void
{
    Http::assertSent(function ($request) use ($stateId) {
        if (! str_contains($request->url(), 'api.linear.app/graphql')) {
            return false;
        }

        if (! str_contains($request['query'], 'issueUpdate')) {
            return false;
        }

        if ($stateId !== null) {
            // Check both inline query and variables for the stateId
            $inQuery = str_contains($request['query'], $stateId);
            $inVariables = ($request['variables']['stateId'] ?? '') === $stateId;

            if (! $inQuery && ! $inVariables) {
                return false;
            }
        }

        return true;
    });
}

/**
 * A `withArgs` matcher for `PullRequestBodyUpdater::setSectionsUsing`: builds the sections from `$liveBody`, as
 * the updater does inside its lock, and matches when `$check` accepts them (always without a check).
 *
 * @param  (Closure(string, int, array<string, string>): bool)|null  $check
 * @return Closure(string, int, Closure(string): array<string, string>): bool
 */
function buildsSections(?Closure $check = null, string $liveBody = ''): Closure
{
    return fn (string $repo, int $number, Closure $build): bool => $check === null ? $build($liveBody) !== null : $check($repo, $number, $build($liveBody));
}

/**
 * Every process the Process fake recorded, in order.
 * Process::assertRan() stops at the first match, so it cannot collect them; a callback that
 * never matches makes assertNotRan() visit every recorded process.
 *
 * @return list<PendingProcess>
 */
function ranProcesses(): array
{
    $processes = [];
    Process::assertNotRan(function (PendingProcess $process) use (&$processes): bool {
        $processes[] = $process;

        return false;
    });

    return $processes;
}

/**
 * Every command the Process fake recorded, in order, each joined into one string.
 *
 * @return list<string>
 */
function ranProcessCommands(): array
{
    return array_map(fn (PendingProcess $process): string => is_array($process->command) ? implode(' ', $process->command) : (string) $process->command, ranProcesses());
}
