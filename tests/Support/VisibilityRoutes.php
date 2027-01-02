<?php

namespace Tests\Support;

use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use Closure;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/**
 * Every route is classified here, so a new route cannot ship without someone
 * deciding what it reveals about a private thread. The coverage test fails
 * on any route that is in none of the four groups.
 */
class VisibilityRoutes
{
    /** Group files of the app API features, one per feature, read in name order. */
    public const GROUPS_DIRECTORY = __DIR__ . '/AppRouteGroups';

    /** Keys whose route names must be claimed by one group file only. */
    private const GROUP_NAME_KEYS = ['global', 'appThreads', 'classified'];

    private const GROUP_KEYS = ['global', 'appThreads', 'appThreadProbes', 'classified', 'sweepWorld', 'sweepHeaders', 'sweepTables'];

    /** @var array<string, array{0: string, 1: string, 2?: array<string, mixed>, 3?: int}> method, uri template, payload, owner status */
    private const PROBES = [
        'threads.show' => ['GET', '/threads/{thread}'],
        'threads.seen' => ['POST', '/threads/{thread}/seen'],
        'threads.star' => ['POST', '/threads/{thread}/star', [], 302],
        'threads.snooze.store' => ['POST', '/threads/{thread}/snooze', ['until' => '+3 days'], 302],
        'threads.snooze.destroy' => ['DELETE', '/threads/{thread}/snooze', [], 302],
        'threads.claim' => ['POST', '/threads/{thread}/claim', [], 302],
        'threads.draft.update' => ['PUT', '/threads/{thread}/draft', ['body' => 'A reply'], 204],
        'threads.title.update' => ['PATCH', '/threads/{thread}/title', ['title' => 'Renamed'], 302],
        'threads.project.update' => ['PUT', '/threads/{thread}/project', [], 302],
        'threads.project.make' => ['POST', '/threads/{thread}/project', ['name' => 'A project'], 302],
        'threads.project.linear' => ['POST', '/threads/{thread}/project/linear', [], 302],
        'threads.project.files.retry' => ['POST', '/threads/{thread}/project/files/retry', [], 302],
        'threads.close' => ['POST', '/threads/{thread}/close', [], 302],
        'threads.reopen' => ['POST', '/threads/{thread}/reopen', [], 302],
        'threads.destroy' => ['DELETE', '/threads/{thread}', [], 302],
        'threads.share.show' => ['GET', '/threads/{thread}/share'],
        'threads.share.update' => ['PUT', '/threads/{thread}/share', ['mode' => 'only_me']],
        'threads.shared-files.team-share' => ['PUT', '/threads/{thread}/files/{sharedFile}/team-share', ['shared' => true]],
        'threads.diff.show' => ['GET', '/threads/{thread}/diff'],
        'threads.diff.files.show' => ['GET', '/threads/{thread}/diff/files/{file}'],
        'threads.environment.show' => ['GET', '/threads/{thread}/environment'],
        'threads.files.tree' => ['GET', '/threads/{thread}/files?scope=repo'],
        'threads.files.show' => ['GET', '/threads/{thread}/files/content?scope=repo&path=README.md'],
        'threads.files.image' => ['GET', '/threads/{thread}/files/image?scope=repo&path=logo.png'],
        'threads.step-images.show' => ['GET', '/threads/{thread}/step-images/0000000000000000000000000000000000000000000000000000000000000000.png', [], 404],
        'threads.files.update' => ['PUT', '/threads/{thread}/files/content', ['scope' => 'repo', 'path' => 'a.txt', 'content' => 'x', 'base_sha256' => ''], 409],
        'threads.preview.warm' => ['POST', '/threads/{thread}/preview/warm'],
        'threads.events.index' => ['GET', '/threads/{thread}/events'],
        'threads.events.show' => ['GET', '/threads/{thread}/events/{sequence}'],
        'threads.local-turns' => ['GET', '/threads/{thread}/local-turns'],
        'threads.runs.log' => ['GET', '/threads/{thread}/runs/{run}/log'],
        'threads.tasks.log' => ['GET', '/threads/{thread}/tasks/{task}/log', [], 404],
        'threads.linear-issues.search' => ['GET', '/threads/{thread}/linear-issues/search?query=login'],
        'threads.linear-issues.preview' => ['GET', '/threads/{thread}/linear-issues/ENG-1/preview', [], 404],
        'threads.linear-issues.store' => ['POST', '/threads/{thread}/linear-issues', ['issue' => 'ENG-1']],
        'threads.linear-issues.create' => ['POST', '/threads/{thread}/linear-issues/create', []],
        'threads.linear-issues.destroy' => ['DELETE', '/threads/{thread}/linear-issues/5', [], 404],
        'threads.linear-issues.answer' => ['POST', '/threads/{thread}/linear-issues/5/answer', ['move' => true], 404],
        'threads.pull-request.store' => ['POST', '/threads/{thread}/pull-request', ['acknowledged_private_publish' => true], 302],
        'threads.teleport-request.store' => ['POST', '/threads/{thread}/teleport-request', ['acknowledged_private_publish' => true]],
        'threads.access-requests.approve' => ['POST', '/threads/{thread}/access-requests/5/approve', [], 404],
        'threads.access-requests.decline' => ['POST', '/threads/{thread}/access-requests/5/decline', [], 404],
        'threads.teleport-request.destroy' => ['DELETE', '/threads/{thread}/teleport-request'],
        'threads.messages.store' => ['POST', '/threads/{thread}/messages', ['message' => ''], 302],
        'threads.messages.retry' => ['POST', '/threads/{thread}/messages/retry'],
        'threads.messages.discard' => ['POST', '/threads/{thread}/messages/discard'],
        'threads.people.index' => ['GET', '/threads/{thread}/people'],
        'threads.comments.store' => ['POST', '/threads/{thread}/comments', ['body' => ''], 302],
        'threads.notes.index' => ['GET', '/threads/{thread}/notes'],
        'threads.notes.store' => ['POST', '/threads/{thread}/notes', ['body' => 'Use the helper.', 'surface' => 'code', 'anchor' => ['repo' => 'other/repo', 'path' => 'a.txt', 'side' => 'new', 'startLine' => 1, 'endLine' => 1, 'lines' => ['x']]], 302],
        'threads.notes.send' => ['POST', '/threads/{thread}/notes/send', ['send_key' => '5b3c1d0e-7f1a-4c53-9a64-0d2f7f6a1e11'], 302],
        'threads.decisions.store' => ['POST', '/threads/{thread}/decisions', ['request_id' => 5, 'reason' => 'They change the same board.'], 302],
        'threads.decisions.choose' => ['POST', '/threads/{thread}/decisions/5/choice', ['choice' => 'first'], 404],
        'threads.decisions.prefer' => ['PUT', '/threads/{thread}/decisions/5/preference', ['variant' => 'a'], 404],
        'threads.decisions.withdraw' => ['POST', '/threads/{thread}/decisions/5/withdrawal', [], 404],
        'threads.connections.store' => ['POST', '/threads/{thread}/connections', [], 404],
        'threads.connections.destroy' => ['DELETE', '/threads/{thread}/connections', [], 404],
        'threads.connection-requests.decide' => ['POST', '/threads/{thread}/connection-requests/5', ['allow' => true], 404],
        'threads.secret-requests.approve' => ['POST', '/threads/{thread}/secret-requests/5/approval', ['source' => 'paste', 'value' => 'a-long-key', 'hosts' => [], 'audience' => 'person'], 404],
        'threads.secret-requests.look' => ['POST', '/threads/{thread}/secret-requests/5/item', [], 404],
        'threads.secret-requests.decline' => ['DELETE', '/threads/{thread}/secret-requests/5', [], 404],
        'threads.secrets.destroy' => ['DELETE', '/threads/{thread}/secrets/5', [], 404],
        'threads.decisions.pick' => ['POST', '/threads/{thread}/decisions/5/pick', ['pick' => 'a'], 404],
        'threads.notes.update' => ['PATCH', '/threads/{thread}/notes/5', ['body' => 'Edited'], 404],
        'threads.notes.destroy' => ['DELETE', '/threads/{thread}/notes/5', [], 404],
        'threads.notes.restore' => ['POST', '/threads/{thread}/notes/5/restore', [], 302],
        'threads.stop' => ['POST', '/threads/{thread}/stop'],
        'threads.claude.try-now' => ['POST', '/threads/{thread}/claude/try-now'],
        'threads.continue' => ['POST', '/threads/{thread}/continue'],
        'threads.restore.retry' => ['POST', '/threads/{thread}/restore/retry'],
        'threads.rebuild-elsewhere' => ['POST', '/threads/{thread}/rebuild-elsewhere'],
        'threads.repositories.update' => ['PATCH', '/threads/{thread}/repositories/{repository}', ['role' => 'context'], 302],
        'threads.repositories.retry' => ['POST', '/threads/{thread}/repositories/{repository}/retry', [], 302],
        'threads.repository-access.ask' => ['POST', '/threads/{thread}/repository-access/ask', ['repo' => 'acme/docs'], 302],
        'threads.repository-access.check' => ['POST', '/threads/{thread}/repository-access/check', ['repo' => 'acme/docs'], 302],
        'threads.stack.show' => ['GET', '/threads/{thread}/stack'],
        'threads.stack.limit' => ['PATCH', '/threads/{thread}/stack/limit', ['limit' => 2]],
        'threads.stack.stop' => ['POST', '/threads/{thread}/stack/stop'],
        'threads.stack.children.store' => ['POST', '/threads/{thread}/stack/children', ['name' => 'scout', 'brief' => 'Look around.', 'kind' => 'research']],
        'threads.stack.children.diff' => ['GET', '/threads/{thread}/stack/children/{child}/diff'],
        'threads.stack.take-over' => ['POST', '/threads/{child}/stack/take-over'],
        'threads.stack.split' => ['POST', '/threads/{child}/stack/split'],
        'threads.stack.drop' => ['POST', '/threads/{child}/stack/drop'],
        'threads.pull-requests.show' => ['GET', '/threads/{thread}/pull-requests'],
        'threads.reviews.findings' => ['GET', '/threads/{thread}/reviews/12/findings?repo=example/web', [], 404],
        'threads.reviews.range' => ['GET', '/threads/{thread}/reviews/12/range?repo=example/web', [], 404],
        'threads.reviews.address' => ['POST', '/threads/{thread}/reviews/address', ['number' => 12], 302],
        'threads.reviews.resume-deep' => ['POST', '/threads/{thread}/reviews/12/resume-deep', ['repo' => 'example/web'], 404],
        'threads.reviews.once' => ['POST', '/threads/{thread}/reviews/12/once', ['repo' => 'example/web'], 404],
        'threads.review-questions.draft' => ['PUT', '/threads/{thread}/review-questions/999999/draft', ['step' => 's1', 'choices' => []], 404],
        'threads.review-questions.send' => ['POST', '/threads/{thread}/review-questions/999999/send', ['version' => 1], 404],
        'threads.review-items' => ['POST', '/threads/{thread}/review-items', ['repo' => 'example/web', 'number' => 12, 'key' => 'finding:1', 'action' => 'fix'], 404],
        'threads.feedback.reply' => ['POST', '/threads/{thread}/feedback/reply', ['repo' => 'example/web', 'number' => 12, 'key' => 'thread:1', 'body' => 'Thanks'], 404],
        'threads.feedback.choose' => ['POST', '/threads/{thread}/feedback/choose', ['repo' => 'example/web', 'number' => 12, 'clash' => 'a', 'login' => null], 404],
        'threads.feedback.ask-again' => ['POST', '/threads/{thread}/feedback/ask-again', ['repo' => 'example/web', 'number' => 12, 'login' => 'sam'], 404],
        'threads.feedback.sync' => ['POST', '/threads/{thread}/feedback/sync', ['repo' => 'example/web', 'number' => 12], 404],
        'threads.review-loop' => ['POST', '/threads/{thread}/review-loop', ['repo' => 'example/web', 'number' => 12, 'action' => 'fix_all'], 404],
        'threads.review-items.take-off' => ['POST', '/threads/{thread}/review-items/999999/take-off', [], 404],
        'threads.review-items.reply.update' => ['PUT', '/threads/{thread}/review-items/999999/reply', ['body' => 'Thanks'], 404],
        'threads.review-items.reply.post' => ['POST', '/threads/{thread}/review-items/999999/reply', [], 404],
        'threads.pull-requests.order' => ['PUT', '/threads/{thread}/pull-requests/order', ['order' => [999999]], 302],
        'threads.pull-requests.fix' => ['POST', '/threads/{thread}/pull-requests/{row}/fix', [], 202],
        'threads.pull-requests.merge' => ['POST', '/threads/{thread}/pull-requests/{row}/merge', ['head_sha' => 'abc1234'], 202],
        'threads.pull-requests.merge-all' => ['POST', '/threads/{thread}/pull-requests/merge-all', ['heads' => ['1' => 'abc1234']], 422],
        'threads.pull-requests.draft' => ['POST', '/threads/{thread}/pull-requests/{row}/draft', [], 202],
        'threads.pull-requests.ready' => ['POST', '/threads/{thread}/pull-requests/{row}/ready', [], 202],
        'threads.pull-requests.update-branch' => ['POST', '/threads/{thread}/pull-requests/{row}/update-branch', ['head_sha' => 'abc1234'], 202],
        'threads.pull-requests.request-review' => ['POST', '/threads/{thread}/pull-requests/{row}/request-review', ['reviewers' => ['jane']], 202],
        'threads.pull-requests.armed-merge.store' => ['POST', '/threads/{thread}/pull-requests/{row}/armed-merge', ['head_sha' => 'abc1234'], 422],
        'threads.pull-requests.armed-merge.destroy' => ['DELETE', '/threads/{thread}/pull-requests/{row}/armed-merge', [], 404],
        'threads.pull-requests.armed-merge.address' => ['POST', '/threads/{thread}/pull-requests/{row}/armed-merge/address', [], 422],
        'threads.armed-merges.destroy' => ['DELETE', '/threads/{thread}/armed-merges/1', [], 404],
        'threads.armed-merges.again' => ['POST', '/threads/{thread}/armed-merges/1/again', ['head_sha' => 'abc1234'], 422],
        'threads.preview.status' => ['GET', '/threads/{thread}/preview/status'],
        'threads.preview.heartbeat' => ['POST', '/threads/{thread}/preview/heartbeat'],
        'threads.preview.restore' => ['POST', '/threads/{thread}/preview/restore', [], 202],
        'threads.terminal-sessions.store' => ['POST', '/threads/{thread}/terminal-sessions', [], 403],
        'threads.repository-answer.store' => ['POST', '/threads/{thread}/repository-answer'],
        'threads.step-limit.store' => ['POST', '/threads/{thread}/step-limit'],
        'threads.holds.answer' => ['POST', '/threads/{thread}/holds/{hold}/answer', ['answer' => 'allow_once'], 403],
        'threads.allowances.destroy' => ['DELETE', '/threads/{thread}/allowances/{allowance}', [], 403],
        'threads.agents.log' => ['GET', '/threads/{thread}/agents/{agent}/log'],
        'threads.agents.stop' => ['POST', '/threads/{thread}/agents/{agent}/stop'],
        'threads.agents.stop-all' => ['POST', '/threads/{thread}/agents/stop'],
        'threads.agents.messages.store' => ['POST', '/threads/{thread}/agents/{agent}/messages', ['message' => 'Look at the config too.']],
        'threads.retry' => ['POST', '/threads/{thread}/retry'],
        'threads.cancel-retry' => ['DELETE', '/threads/{thread}/retry'],
        'threads.continue-work.retry' => ['POST', '/threads/{thread}/continue-work/retry', [], 409],
        'threads.continue-work.skip' => ['POST', '/threads/{thread}/continue-work/skip', [], 409],
        'threads.run-next' => ['POST', '/threads/{thread}/run-next'],
        'threads.rerun' => ['POST', '/threads/{child}/rerun'],
        'threads.ci.rerun' => ['POST', '/threads/{thread}/ci/rerun'],
        'threads.ci.sync-branch' => ['POST', '/threads/{thread}/ci/sync-branch'],
        'threads.settings.reset' => ['POST', '/threads/{thread}/settings/reset'],
        'threads.settings.accept' => ['POST', '/threads/{thread}/settings/accept'],
        'threads.ci.refresh' => ['POST', '/threads/{thread}/ci/refresh'],
        'threads.usage-limit.check' => ['POST', '/threads/{thread}/usage-limit/check'],
        'threads.account.update' => ['PUT', '/threads/{thread}/account', ['claude_account_id' => 1]],
        'threads.cancel' => ['POST', '/threads/{thread}/cancel'],
        'threads.move' => ['POST', '/threads/{thread}/move', ['repo' => 'nope']],
        'threads.setup-and-continue' => ['POST', '/threads/{thread}/setup-and-continue'],
        'threads.request-review' => ['POST', '/threads/{thread}/request-review'],
        'threads.retry-render' => ['POST', '/threads/{thread}/retry-render'],
        'threads.walkthrough.skip-filming' => ['POST', '/threads/{thread}/walkthrough/skip-filming'],
        'threads.wip-rescue.dismiss' => ['POST', '/threads/{thread}/wip-rescue/dismiss', [], 302],
        'threads.clarification-answers.store' => ['POST', '/threads/{thread}/clarification-answers', ['answers' => []]],
        'threads.open-questions.answer' => ['POST', '/threads/{thread}/open-questions', ['answers' => ['Yes']], 302],
        'threads.open-questions.dismiss' => ['DELETE', '/threads/{thread}/open-questions'],
        'threads.co-owner.approve' => ['POST', '/threads/{thread}/co-owner/approve'],
        'threads.co-owner.request-changes' => ['POST', '/threads/{thread}/co-owner/request-changes', ['feedback' => 'x']],
        'threads.co-owner.reject' => ['POST', '/threads/{thread}/co-owner/reject'],
        'threads.co-owner.withdraw' => ['POST', '/threads/{thread}/co-owner/withdraw'],
        'threads.co-owner.check-access' => ['POST', '/threads/{thread}/co-owner/check-access'],
        'threads.co-owner.tag' => ['POST', '/threads/{thread}/co-owner/tag', ['user_id' => 1]],
        'threads.co-owner.decline' => ['POST', '/threads/{thread}/co-owner/decline'],
        'threads.co-owner.candidates' => ['GET', '/threads/{thread}/co-owner/candidates'],
        'threads.queued-messages.update' => ['PATCH', '/threads/{thread}/queued-messages/5', ['mode' => 'queue']],
        'threads.queued-messages.destroy' => ['DELETE', '/threads/{thread}/queued-messages/5'],
        'threads.queue.resume' => ['POST', '/threads/{thread}/queue/resume'],
        'threads.queue.order' => ['PUT', '/threads/{thread}/queue/order', ['ids' => [1]]],
        // The probed thread is no idea, so it answers its owner like a missing one too.
        'threads.idea.update' => ['PUT', '/threads/{thread}/idea', ['action' => 'bring_back'], 404],
        'tasks.show' => ['GET', '/tasks/{task}'],
        'tasks.pr-images.show' => ['GET', '/tasks/{task}/pr-images/abc123', [], 404],
        'artifacts.show' => ['GET', '/artifacts/{task}/shot.png'],
        'artifacts.viewer' => ['GET', '/artifacts/{task}/viewer/shot.png'],
        'task-attachments.show' => ['GET', '/task-attachments/{attachment}'],
        'deployments.show' => ['GET', '/deployments/{deployment}'],
        'deployments.hibernation.update' => ['PATCH', '/deployments/{deployment}/hibernation', ['long_lived' => true]],
        'deployments.rebuild' => ['POST', '/deployments/{deployment}/rebuild'],
        'deployments.destroy' => ['DELETE', '/deployments/{deployment}'],
        'deployments.share.store' => ['POST', '/deployments/{deployment}/share', ['expires_in_days' => 3]],
        'deployments.share.destroy' => ['DELETE', '/deployments/{deployment}/share'],
        'pr-reviews.for-pr' => ['GET', '/pr-reviews/for/' . VisibilityWorld::REPO . '/{pr}'],
        'pr-reviews.for-pr.rerun' => ['POST', '/pr-reviews/for/' . VisibilityWorld::REPO . '/{pr}/rerun'],
        'pr-reviews.for-pr.runs.log' => ['GET', '/pr-reviews/for/' . VisibilityWorld::REPO . '/50/runs/{task}/log', [], 404],
        'repos.runs.show' => ['GET', '/repos/' . VisibilityWorld::REPO . '/runs/{task}', [], 404],
        'repos.runs.log' => ['GET', '/repos/' . VisibilityWorld::REPO . '/runs/{task}/log', [], 404],
        'pr-reviews.for-pr.runs.rerun' => ['POST', '/pr-reviews/for/' . VisibilityWorld::REPO . '/50/runs/{task}/rerun', [], 404],
    ];

    /**
     * Routes whose parameters bind a thread, task, run, deployment, attachment,
     * artifact or PR review. A hidden id must answer exactly like `missingUri`.
     * `ownerStatus` is the status the owner gets when it is not a plain
     * success (the control must still prove the owner is not turned away).
     *
     * @return array<string, array{method: string, uri: string, payload?: array<string, mixed>, missingUri: string, ownerStatus?: int}>
     */
    public static function probes(VisibilityWorld $world): array
    {
        $thread = $world->thread->public_id;
        $task = $world->task->public_id;
        $deployment = $world->deployment->public_id;
        $missing = $world->missingId;
        $missingPublicId = 'zzzzzzzz';

        $probes = self::PROBES;

        $result = [];
        foreach ($probes as $name => $probe) {
            $uri = fn (int $id): string => strtr($probe[1], [
                '{thread}' => $id === $missing ? $missingPublicId : $thread,
                '{child}' => $id === $missing ? $missingPublicId : $world->child->public_id,
                '{task}' => $id === $missing ? $missingPublicId : $task,
                '{deployment}' => $id === $missing ? $missingPublicId : $deployment,
                '{attachment}' => (string) ($id === $missing ? $missing : $world->attachment->id),
                '{repository}' => (string) ($id === $missing ? $missing : $world->repository->id),
                '{sharedFile}' => $id === $missing ? '0000000000000000000000000z' : (string) $world->sharedFile->public_id,
                '{file}' => (string) ($id === $missing ? $missing : $world->diffFile->id),
                '{sequence}' => (string) ($id === $missing ? $missing : $world->event->sequence),
                '{agent}' => $id === $missing ? 'zzzzzzzz' : $world->agent->task_id,
                '{hold}' => $id === $missing ? 'zzzzzzzz' : $world->hold->public_id,
                '{allowance}' => $id === $missing ? 'zzzzzzzz' : $world->allowance->public_id,
                '{run}' => (string) ($id === $missing ? $missing : $world->run->id),
                '{row}' => (string) ($id === $missing ? $missing : $world->pullRequestRow->id),
                '{pr}' => (string) ($id === $missing ? $missing : $world->prReview->pr_number),
            ]);

            $result[$name] = [
                'method' => $probe[0],
                'uri' => $uri(0),
                'payload' => $probe[2] ?? [],
                'missingUri' => $uri($missing),
                ...(isset($probe[3]) ? ['ownerStatus' => $probe[3]] : []),
            ];
        }

        // The auth bounce names the preview by host, not by id, and is signed.
        $bounce = fn (string $host): string => URL::temporarySignedRoute('deployments.auth-bounce', now()->addHour(), ['to' => "https://{$host}/"]);
        $result['deployments.auth-bounce'] = [
            'method' => 'GET',
            'uri' => $bounce(VisibilityWorld::HOSTNAME),
            'payload' => [],
            'missingUri' => $bounce('missing-preview.test'),
            'ownerStatus' => 302,
        ];

        return $result;
    }

    /**
     * Routes proven to carry no thread-derived data.
     *
     * @return list<string>
     */
    public static function global(): array
    {
        return [
            // Sign-in and OAuth hand-offs: no thread data.
            'auth.google', 'auth.google.callback', 'auth.linear.redirect', 'auth.linear.callback',
            // Closes only threads that the list of the page shows the person, and answers with a number. ErrorFixesTest covers which ones.
            'observations.close',
            // Deploy-wide configuration screens: repositories, skills, MCP, prompts, channels, health, settings.
            'channels', 'health', 'health.refresh', 'health.check.refresh',
            // The answer comes from GitHub and says nothing about a thread. RepositoryAccessSweepTest covers who sees which repository.
            'repository-access.check', 'repos', 'repos.create', 'repos.store', 'repos.bulk-store', 'repos.adding', 'repos.github-search', 'repos.github-accounts.check', 'repos.github-detect', 'repos.edit', 'repos.runs.index', 'repos.runs.retry',
            'repos.update', 'repos.destroy', 'repos.toggle-active', 'repos.rerun-setup', 'repos.config.refresh',
            'repos.config.migrate', 'repos.review-open-prs', 'repos.review-deep.update', 'repos.concerns.draft', 'repos.risk-profile.show',
            'repos.rebuild-deployments', 'repos.manifest.update', 'repos.dataset.enable', 'repos.dataset.disable', 'repos.dataset.retry', 'repos.sentry-alerts.retry',
            'repos.claude-account.update', 'repos.approvals.show', 'repos.approvals.update', 'repos.approvals.check', 'repos.approvals.review', 'repos.settings.show',
            'skills', 'skills.install', 'skills.update', 'skills.upgrade', 'skills.destroy',
            'marketplaces.store', 'marketplaces.refresh', 'marketplaces.destroy',
            'mcp', 'mcp.destroy',
            'prompts', 'prompts.show', 'prompts.update', 'prompts.reset', 'prompts.preview', 'prompts.versions.show',
            'settings.claude-accounts', 'settings.claude-accounts.store', 'settings.claude-accounts.update',
            'settings.claude-accounts.destroy', 'settings.claude-accounts.rotate', 'settings.claude-accounts.routes.update',
            'settings.claude-accounts.stand-in.store', 'settings.claude-accounts.stand-in.destroy', 'settings.claude-accounts.stopped-reviews.run', 'settings.claude-accounts.fallback.update', 'settings.claude-accounts.conversation.update',
            'settings.github.connect', 'settings.github.callback', 'settings.github.disconnect',
            'settings.linear', 'settings.linear.update', 'settings.linear.disconnect',
            'settings.video', 'settings.video.update', 'settings.video.logo.destroy', 'settings.video.reset', 'settings.video.sample',
            'settings.limits', 'settings.limits.update', 'settings.limits.reset',
            // One server and its template copies, with the totals that the swept servers.index shows; ServersPageTest covers that members see no repository name.
            'servers.show', 'servers.copies.retry', 'servers.settings.update', 'servers.drain.store', 'servers.drain.destroy',
            // Review settings and the answers to the weekly tuning suggestions: admin pages, no thread data.
            'settings.pr-review', 'settings.pr-review.update', 'settings.pr-review.reset', 'pr-reviews.suggestions.apply', 'pr-reviews.suggestions.apply-prompts', 'pr-reviews.suggestions.dismiss', 'pr-reviews.suggestions.open-pull-request',
            // A rating of a finding of a review: written for the person who rates, no thread data comes back.
            'review-findings.rating',
            // One pull request as GitHub shows it to this person, with their own draft. ReviewPageTest covers who sees which repository, and only a thread the person can open is linked.
            'reviews.show', 'reviews.files', 'reviews.tree', 'reviews.content', 'reviews.images.show', 'reviews.linear-issues',
            'reviews.viewed', 'reviews.comments.save', 'reviews.comments.delete', 'reviews.submit', 'reviews.ask', 'reviews.merge', 'reviews.link-issue', 'reviews.unlink-issue', 'reviews.self-review', 'reviews.fixes',
            // Account usage readings, no thread data; UsageLimitsPageTest covers that a person sees only their own and the shared accounts.
            'usage',
            // Covering a shared account with one's own, no thread data; the controller checks who may start and stop a cover.
            'usage.cover.store', 'usage.cover.destroy',
            // The product changelog is the same for everyone; the visit time is stored on the viewer only.
            'changelog', 'changelog.latest', 'changelog.dismiss',
            // Whether Yak is updating is the same for everyone and holds no thread data.
            'yak-update',
            'profile.edit', 'profile.update', 'profile.direct-messages.update', 'profile.default-thread-visibility.update', 'profile.email-addresses.store',
            'profile.email-addresses.destroy', 'profile.email-addresses.resend', 'verification.resend', 'account.destroy',
            'email-addresses.confirm.show', 'email-addresses.confirm',
            'video-theme.logo', 'video-theme.sample',
            // Device pairing and the viewer's own paired devices: per user, no thread data.
            'device.show', 'device.approve', 'device.deny', 'settings.devices', 'settings.devices.destroy',
            // New-thread form and creation: reads the repositories the viewer can open and their own accounts only.
            'threads.new', 'threads.new.form', 'threads.store', 'threads.repository-access', 'threads.repository-setup',
            // Names the threads that work on a pull request; ExistingWorkListTest covers what a private one gives away.
            'threads.existing-work', 'threads.my-pull-requests',
            // The viewer's own Linear tickets; LinearTicketsTest covers that a private thread leaves no trace on them.
            'threads.linear-tickets', 'threads.linear-tickets.show', 'threads.linear-tickets.image', 'threads.linear-people', 'threads.linear-people.pick',
            // Device-token protocol for the app: phones, no web session; instance is public discovery, me reads the device owner only.
            'app.instance', 'app.device.code', 'app.device.token', 'app.device.pair', 'app.me', 'app.device.destroy', 'app.action-runs.show',
            // A queued action's run: the person who started it or anyone who may view its thread; ActionRunTest covers a stranger.
            // Web-session routes that read only the signed-in user's own pairing codes.
            'settings.devices.pairing-codes.store', 'settings.devices.pairing-codes.show',
            // Device-token protocol for the CLI: no web session; each controller resolves the thread through the device owner's visibility.
            'cli.device.code', 'cli.device.token', 'cli.me', 'cli.device.destroy', 'cli.repos.resolve',
            'GET api/cli/v1/threads/by-session/{sessionId}', 'GET api/cli/v1/threads/{thread}', 'POST api/cli/v1/teleports',
            'GET api/cli/v1/teleports/{teleport}', 'POST api/cli/v1/teleports/{teleport}/complete',
            'POST api/cli/v1/teleports/{teleport}/cancel', 'GET api/cli/v1/threads/{thread}/stack-messages',
            'POST api/cli/v1/threads/{thread}/stack-messages/ack', 'GET api/cli/v1/threads/{thread}/ssh',
            'GET api/cli/v1/threads/{thread}/session/length', 'POST api/cli/v1/threads/{thread}/session/append',
            'POST api/cli/v1/threads/{thread}/session/checkpoint', 'PUT api/cli/v1/threads/{thread}/session/file',
            'GET api/cli/v1/threads/{thread}/session/files', 'GET api/cli/v1/threads/{thread}/session/read',
            'GET api/cli/v1/threads/{thread}/session/tree',
            // Per-user settings: the viewer's own SSH keys and push devices; no thread data.
            'settings.ssh-keys', 'settings.ssh-keys.store', 'settings.ssh-keys.refresh', 'settings.ssh-keys.destroy',
            'settings.notifications', 'settings.notifications.preferences', 'settings.notifications.devices.store',
            'settings.notifications.devices.update', 'settings.notifications.devices.destroy', 'settings.notifications.devices.test',
            // The team file, which everyone may read, and the viewer's own file; no thread data.
            'settings.agents-md', 'settings.agents-md.update',
            // The viewer's own writing style; no thread data.
            'settings.writing-style.update',
            // The viewer's own sidebar grouping preference; no thread data.
            'settings.lists.update',
            'settings.linear-ticket-list.update',
            'settings.thread-list.update',
            // The viewer's own look; no thread data.
            'settings.look', 'settings.look.update', 'settings.look.reset',
            // Broker-only SSH protocol behind the internal token: no signed-in user exists to filter for.
            'internal.ssh.authorized-keys', 'internal.ssh.listeners', 'internal.ssh.wake', 'internal.ssh.terminal-redeem', 'internal.ssh.terminal-check', 'internal.ssh.activity',
            // Home renders the welcome page or redirects to the viewer's most recent thread; the thread query runs under the visibility scope.
            'home',
            // Public install script for the CLI; holds no thread data and no secrets.
            'install',
            // Mermaid's public browser build for shared Markdown pages; no thread data.
            'shared-files.mermaid',
            // Admin-only people list and role change; user records only, no thread data.
            'settings.people', 'settings.people.update',
            // Admin-only dataset logins: names and who asks for them, never a value; no thread data.
            'settings.dataset-logins', 'settings.dataset-logins.store', 'settings.dataset-logins.update', 'settings.dataset-logins.destroy',
            // Creates a task; reads nothing of another person's thread.
            // Token-only public image roles for PR bodies; the route lists nothing and resolves by a 26 character token.
            'artifacts.public',
            // Review line pills: a kind and a line label only, no task or pull request data.
            'review-pills.show',
            // One shared file by its 26 character id: thread readers, or any signed-in user once the file is shared with the team; everyone else gets the page that asks the thread's owner for access.
            'shared-files.show', 'shared-files.raw',
            // Asking for access tells a signed-in teammate that a private thread exists and who owns it, nothing else; ThreadAccessRequestTest covers it.
            'threads.access-requests.store',
            // Host-only protocol for the broker and the CLI behind the session-store token: no signed-in user exists to filter for.
            'session-store.append', 'session-store.checkpoint', 'session-store.file', 'session-store.files',
            'session-store.length', 'session-store.read', 'session-store.tree',
            // Build Mac protocol behind a Mac's own token: no signed-in person exists to filter for. A run is found only for
            // the Mac that claimed it; MacApiTest covers another Mac and every other token.
            'mac.report', 'mac.runs.files', 'mac.runs.log', 'mac.runs.results', 'mac.runs.finish',
            ...self::groupNames('global'),
        ];
    }

    /**
     * Route names of the app API's thread endpoints; each task adds its own.
     *
     * @return list<string>
     */
    public static function appThreads(string $directory = self::GROUPS_DIRECTORY): array
    {
        return ['app.threads.index', 'app.threads.show', 'app.threads.seen', 'app.threads.events.index', 'app.threads.events.show', 'app.threads.messages.store', 'app.threads.queued-messages.update', 'app.threads.queued-messages.destroy', 'app.threads.clarification-answers.store', 'app.threads.stop', 'app.threads.continue', 'app.threads.restore.retry', 'app.threads.new', 'app.threads.repository-access', 'app.threads.existing-work', 'app.threads.store', 'app.threads.share.show', 'app.threads.share.update', 'app.broadcasting.auth', ...self::groupNames('appThreads', $directory)];
    }

    /**
     * One request per app thread route that takes a thread, for the sweep in
     * ThreadRouteSweepTest. `isDrive` marks the routes a share recipient may
     * not call. `{message}` stands for a queued message uuid.
     *
     * @return array<string, array{method: string, path: string, isDrive: bool, body: array<string, mixed>}>
     */
    public static function appThreadProbes(string $directory = self::GROUPS_DIRECTORY): array
    {
        $probe = self::probe(...);

        $core = [
            'app.threads.show' => $probe('GET', '/threads/{thread}', false),
            'app.threads.seen' => $probe('POST', '/threads/{thread}/seen', false),
            'app.threads.events.index' => $probe('GET', '/threads/{thread}/events', false),
            'app.threads.events.show' => $probe('GET', '/threads/{thread}/events/1', false),
            'app.threads.share.show' => $probe('GET', '/threads/{thread}/share', false),
            'app.threads.share.update' => $probe('PUT', '/threads/{thread}/share', true, ['mode' => 'only_me']),
            'app.threads.messages.store' => $probe('POST', '/threads/{thread}/messages', true, ['message' => 'Please retry the upload.', 'send_key' => '6f1d7c0e-5b7a-4a52-9c1e-0d2f3a4b5c6d']),
            'app.threads.queued-messages.update' => $probe('PATCH', '/threads/{thread}/queued-messages/{message}', true, ['text' => 'Edited text']),
            'app.threads.queued-messages.destroy' => $probe('DELETE', '/threads/{thread}/queued-messages/{message}', true),
            'app.threads.clarification-answers.store' => $probe('POST', '/threads/{thread}/clarification-answers', true, ['answers' => []]),
            'app.threads.stop' => $probe('POST', '/threads/{thread}/stop', true),
            'app.threads.continue' => $probe('POST', '/threads/{thread}/continue', true),
            'app.threads.restore.retry' => $probe('POST', '/threads/{thread}/restore/retry', true),
        ];

        foreach (self::groupsIn($directory) as $name => $group) {
            $duplicates = array_keys(array_intersect_key($core, $group['appThreadProbes'] ?? []));

            if ($duplicates !== []) {
                throw new InvalidArgumentException("Route group {$name}.php probes a core route again: " . implode(', ', $duplicates) . '.');
            }
        }

        $groupProbes = self::groupProbes($directory);

        return [...$core, ...$groupProbes];
    }

    /**
     * One sweep probe: a request on a route that takes a thread.
     *
     * @param  array<string, mixed>  $body
     * @return array{method: string, path: string, isDrive: bool, body: array<string, mixed>}
     */
    public static function probe(string $method, string $path, bool $isDrive, array $body = []): array
    {
        return ['method' => $method, 'path' => $path, 'isDrive' => $isDrive, 'body' => $body];
    }

    private static function isProbeShaped(mixed $probe): bool
    {
        return is_array($probe)
            && is_string($probe['method'] ?? null)
            && is_string($probe['path'] ?? null)
            && is_bool($probe['isDrive'] ?? null)
            && is_array($probe['body'] ?? null);
    }

    /**
     * Every group file in name order, keyed by file name without `.php`. A
     * missing folder gives no groups. An unknown key, a value of the wrong
     * shape or a route name claimed by two groups throws.
     *
     * @return array<string, array{global?: list<string>, appThreads?: list<string>, appThreadProbes?: array<string, array{method: string, path: string, isDrive: bool, body: array<string, mixed>}>, classified?: list<string>, sweepWorld?: Closure, sweepHeaders?: array<string, string>, sweepTables?: list<string>}>
     */
    public static function groupsIn(string $directory = self::GROUPS_DIRECTORY): array
    {
        $files = glob($directory . '/*.php') ?: [];
        sort($files);

        $groups = [];
        $claimedBy = [];
        $entryClaimedBy = [];

        foreach ($files as $file) {
            $name = basename($file);
            $group = require $file;

            if (! is_array($group)) {
                throw new InvalidArgumentException("Route group {$name} must return an array.");
            }

            foreach ($group as $key => $value) {
                if (! in_array($key, self::GROUP_KEYS, true)) {
                    throw new InvalidArgumentException("Route group {$name} has the unknown key '{$key}'; allowed: " . implode(', ', self::GROUP_KEYS) . '.');
                }

                $isValid = match ($key) {
                    'sweepWorld' => $value instanceof Closure,
                    'appThreadProbes' => is_array($value) && array_all($value, fn (mixed $probe, mixed $probeName): bool => is_string($probeName) && self::isProbeShaped($probe)),
                    'sweepHeaders' => is_array($value) && array_all($value, fn (mixed $headerValue, mixed $headerName): bool => is_string($headerName) && is_string($headerValue)),
                    default => is_array($value) && array_is_list($value) && array_all($value, fn (mixed $element): bool => is_string($element)),
                };

                if (! $isValid) {
                    throw new InvalidArgumentException("Route group {$name} has the wrong shape under '{$key}'.");
                }
            }

            foreach (['appThreadProbes' => 'Probe', 'sweepHeaders' => 'Header'] as $key => $label) {
                foreach (array_keys($group[$key] ?? []) as $entryName) {
                    if (isset($entryClaimedBy[$key][$entryName])) {
                        throw new InvalidArgumentException("{$label} '{$entryName}' is defined by two groups: {$entryClaimedBy[$key][$entryName]} and {$name}.");
                    }

                    $entryClaimedBy[$key][$entryName] = $name;
                }
            }

            foreach (self::GROUP_NAME_KEYS as $key) {
                foreach ($group[$key] ?? [] as $routeName) {
                    if (isset($claimedBy[$routeName])) {
                        throw new InvalidArgumentException("Route name '{$routeName}' is claimed by two groups: {$claimedBy[$routeName]} and {$name}.");
                    }

                    $claimedBy[$routeName] = $name;
                }
            }

            $groups[basename($file, '.php')] = $group;
        }

        return $groups;
    }

    /**
     * The names under one list key across all groups.
     *
     * @param  'global'|'appThreads'|'classified'|'sweepTables'  $key
     * @return list<string>
     */
    public static function groupNames(string $key, string $directory = self::GROUPS_DIRECTORY): array
    {
        return array_merge(...array_map(
            fn (array $group): array => $group[$key] ?? [],
            array_values(self::groupsIn($directory)),
        ));
    }

    /**
     * @return array<string, array{method: string, path: string, isDrive: bool, body: array<string, mixed>}>
     */
    public static function groupProbes(string $directory = self::GROUPS_DIRECTORY): array
    {
        return array_merge([], ...array_map(
            fn (array $group): array => $group['appThreadProbes'] ?? [],
            array_values(self::groupsIn($directory)),
        ));
    }

    /**
     * @return array<string, string>
     */
    public static function groupHeaders(string $directory = self::GROUPS_DIRECTORY): array
    {
        return array_merge([], ...array_map(
            fn (array $group): array => $group['sweepHeaders'] ?? [],
            array_values(self::groupsIn($directory)),
        ));
    }

    /**
     * @return list<Closure(array{thread: Thread, owner: User, repository: ThreadRepository}): array<string, string>>
     */
    public static function groupWorlds(string $directory = self::GROUPS_DIRECTORY): array
    {
        return array_values(array_filter(array_map(
            fn (array $group): ?Closure => $group['sweepWorld'] ?? null,
            array_values(self::groupsIn($directory)),
        )));
    }

    /**
     * Routes with no id that list or aggregate across threads. Each is swept
     * for leaks in VisibilityListSurfacesTest.
     *
     * @return list<string>
     */
    public static function lists(): array
    {
        return ['tasks', 'threads.list', 'threads.log', 'deployments', 'costs', 'analytics', 'system', 'servers.index', 'pr-reviews', 'observations', 'palette.search', 'ideas', 'observations.open'];
    }

    /**
     * Preview host endpoints that resolve a deployment or thread by hostname,
     * swept in VisibilityPreviewHostsTest and ThreadPreviewVisibilityTest.
     * The deployment-host sweep there maps every name below to a request, and
     * fails on a name it does not know.
     *
     * @return list<string>
     */
    public static function hosts(): array
    {
        return ['deployments.preview-auth', 'deployments.status', 'deployments.wake', 'threads.preview.wake', 'threads.preview.host-status'];
    }

    /**
     * Application routes (vendor and closure routes excluded), keyed by the
     * name the groups above use.
     *
     * @return array<string, LaravelRoute>
     */
    public static function applicationRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uses = $route->getAction('uses');

            if (! is_string($uses) || ! str_starts_with($uses, 'App\\')) {
                continue;
            }

            $routes[$route->getName() ?? $route->methods()[0] . ' ' . $route->uri()] = $route;
        }

        return $routes;
    }

    /**
     * The probe names, known without a database (dataset providers run before the app boots).
     *
     * @return list<string>
     */
    public static function probeNames(): array
    {
        return [...array_keys(self::PROBES), 'deployments.auth-bounce'];
    }
}
