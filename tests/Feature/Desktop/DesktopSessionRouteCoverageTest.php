<?php

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;

/*
 * A web session that came from a Mac token must not hand out access that outlives the Mac's removal. `not.desktop` is a
 * deny list, so this test asks, for every web route that changes state, which list it is in.
 */

/** @return list<string> */
function desktopCoverageRefusedByMiddleware(): array
{
    return [
        'device.approve',
        'profile.email-addresses.resend',
        'profile.email-addresses.store',
        'settings.devices.pairing-codes.store',
        'settings.github.callback',
        'settings.github.connect',
        'settings.notifications.devices.store',
        'settings.ssh-keys.store',
    ];
}

/** Refused inside the controller, only for the part that hands out access. @return list<string> */
function desktopCoverageRefusedByController(): array
{
    return [
        'profile.update',
        'automations.toggle',
    ];
}

/** Reviewed and allowed in a Mac session, by reason. @return array<string, list<string>> */
function desktopCoverageAllowed(): array
{
    return [
        'Answers 404 to every unknown address and changes nothing' => [
            'unnamed {unknownAddress}',
        ],
        'Starts or ends this very session; nothing outlives it' => [
            'login.store',
            'logout',
            'password.confirm.store',
            'desktop.session',
            'app.embed.session',
            'verification.resend',
            'unnamed broadcasting/auth',
        ],
        'Needs the signed link from the mailbox; adding and resending an address are refused' => [
            'email-addresses.confirm',
        ],
        'Uses the browser session and a gate; grants no access to Yak' => [
            'telemetry-ui.api.issues.store',
            'telemetry-ui.api.monitors.destroy',
            'telemetry-ui.api.monitors.store',
            'telemetry-ui.api.view-state',
        ],
        'Links or unlinks a Linear ticket on a thread; grants no access to Yak' => [
            'threads.linear-issues.store',
            'threads.linear-issues.create',
            'threads.linear-issues.destroy',
            'threads.linear-issues.answer',
        ],
        'A single-use terminal token, valid for a minute' => [
            'reviews.app.terminal-sessions.store',
            'threads.terminal-sessions.store',
        ],
        'Allowed by decision: a public link to one preview, with an end date, visible and revocable; it signs nobody in' => [
            'deployments.share.store',
        ],
        'Removes or turns off access and grants none' => [
            'device.deny',
            'settings.devices.destroy',
            'settings.ssh-keys.destroy',
            'profile.email-addresses.destroy',
            'settings.github.disconnect',
            'settings.linear.disconnect',
            'settings.notifications.devices.destroy',
            'account.destroy',
            'connections.destroy',
            'settings.dataset-logins.destroy',
            'connections.sign-out',
            'marketplaces.destroy',
            'mcp.destroy',
            'skills.destroy',
            'settings.claude-accounts.destroy',
            'deployments.share.destroy',
            'prompts.reset',
        ],
        'Machine endpoints with their own credentials, no browser session' => [
            'internal.ssh.activity',
            'internal.ssh.authorized-keys',
            'internal.ssh.terminal-check',
            'internal.ssh.terminal-redeem',
            'internal.ssh.wake',
            'session-store.append',
            'session-store.checkpoint',
            'session-store.file',
        ],
        'Thread list filters (own or shared saved views) and a dismissed changelog card; grants no access, issues no credential' => [
            'changelog.dismiss',
            'threads.views.store',
            'threads.views.update',
            'threads.views.destroy',
            'threads.views.hidden',
            'reviews.sync',
            'reviews.views.store',
            'reviews.views.destroy',
        ],
        'Lends or takes back the person\'s own Claude account for a shared one until its limit resets; grants no access to Yak' => [
            'usage.cover.store',
            'usage.cover.destroy',
        ],
        'Asks or stops a question, marks answers as seen or starts a normal thread in the person\'s own Ask Yak conversation, whose tools only read or run in a sandbox without network; issues no credential' => [
            'ask.store',
            'ask.stop',
            'ask.seen',
            'ask.threads.store',
        ],
        'Asks a question about a pull request, in a sandbox without network, or adds a comment to the pending review that only the person sees; issues no credential' => [
            'reviews.questions.store',
        ],
        'Runs, changes or removes the running copy, a case or the video of a pull request, or starts a thread as the person; issues no credential' => [
            'reviews.app.open',
            'reviews.app.restart',
            'reviews.app.choose',
            'reviews.app.cases.store',
            'reviews.app.cases.destroy',
            'reviews.app.fix',
            'reviews.video.record',
        ],
        'Work inside a thread as the person; issues no credential that outlives the Mac' => [
            'pr-reviews.for-pr.rerun',
            'pr-reviews.for-pr.runs.rerun',
            'review-findings.rating',
            'threads.account.update',
            'threads.access-requests.approve',
            'threads.access-requests.decline',
            'threads.access-requests.store',
            'threads.agents.messages.store',
            'threads.agents.stop',
            'threads.allowances.destroy',
            'threads.agents.stop-all',
            'threads.api-requests.destroy',
            'threads.api-requests.keys.reset',
            'threads.api-requests.responses.cancel',
            'threads.api-requests.store',
            'threads.api-requests.update',
            'threads.cancel',
            'threads.cancel-retry',
            'threads.checklist.update',
            'threads.ci.rerun',
            'threads.ci.sync-branch',
            'threads.ci.refresh',
            'threads.usage-limit.check',
            'threads.clarification-answers.store',
            'observations.close',
            'threads.claude.try-now',
            'threads.close',
            'threads.holds.answer',
            'threads.settings.accept',
            'threads.settings.reset',
            'threads.co-owner.approve',
            'threads.co-owner.check-access',
            'threads.co-owner.decline',
            'threads.co-owner.reject',
            'threads.co-owner.request-changes',
            'threads.co-owner.tag',
            'threads.co-owner.withdraw',
            'threads.comments.store',
            'threads.connection-requests.decide',
            'threads.connections.destroy',
            'threads.connections.store',
            'threads.continue',
            'threads.continue-work.retry',
            'threads.continue-work.skip',
            'threads.decisions.choose',
            'threads.decisions.pick',
            'threads.decisions.prefer',
            'threads.decisions.store',
            'threads.decisions.withdraw',
            'threads.destroy',
            'threads.draft.update',
            'threads.files.update',
            'threads.messages.discard',
            'threads.messages.retry',
            'threads.messages.store',
            'threads.move',
            'threads.notes.destroy',
            'threads.notes.restore',
            'threads.notes.send',
            'threads.notes.send-now',
            'threads.notes.store',
            'threads.notes.update',
            'threads.open-questions.answer',
            'threads.open-questions.dismiss',
            'threads.plan.parts.destroy',
            'threads.plan.parts.retry',
            'threads.plan.parts.update',
            'threads.plan.start',
            'threads.preview.heartbeat',
            'threads.preview.restore',
            'threads.preview.warm',
            'threads.pull-request.store',
            'threads.pull-requests.fix',
            'threads.pull-requests.merge',
            'threads.pull-requests.merge-all',
            'threads.pull-requests.draft',
            'threads.pull-requests.ready',
            'threads.pull-requests.update-branch',
            'threads.pull-requests.request-review',
            'threads.pull-requests.armed-merge.store',
            'threads.pull-requests.armed-merge.destroy',
            'threads.pull-requests.armed-merge.address',
            'threads.armed-merges.destroy',
            'threads.armed-merges.again',
            'threads.pull-requests.order',
            'threads.queue.order',
            'threads.queue.resume',
            'threads.queued-messages.destroy',
            'threads.queued-messages.update',
            'threads.reopen',
            'threads.repositories.retry',
            'threads.repositories.update',
            'threads.repository-access.ask',
            'threads.repository-access.check',
            'threads.repository-answer.store',
            'threads.request-review',
            'threads.reviews.address',
            'threads.reviews.once',
            'threads.reviews.resume-deep',
            'threads.review-questions.draft',
            'threads.review-questions.send',
            'threads.review-items',
            'threads.review-loop',
            'threads.feedback.reply',
            'threads.feedback.choose',
            'threads.feedback.ask-again',
            'threads.feedback.sync',
            'threads.review-items.take-off',
            'threads.review-items.reply.update',
            'threads.review-items.reply.post',
            'threads.rerun',
            'threads.restore.retry',
            'threads.retry',
            'threads.retry-render',
            'threads.run-next',
            'threads.seen',
            'threads.setup-and-continue',
            'threads.share.update',
            'threads.shared-files.team-share',
            'threads.stack.children.store',
            'threads.stack.drop',
            'threads.stack.limit',
            'threads.stack.split',
            'threads.stack.stop',
            'threads.stack.take-over',
            'threads.snooze.store',
            'threads.snooze.destroy',
            'threads.star',
            'threads.claim',
            'threads.step-limit.store',
            'threads.stop',
            'threads.store',
            'threads.teleport-request.destroy',
            'threads.teleport-request.store',
            'threads.title.update',
            'threads.walkthrough.skip-filming',
            'threads.idea.update',
            'threads.wip-rescue.dismiss',
        ],
        'Projects and the place of a thread in them, as the person; grants no access to Yak and issues no credential' => [
            'projects.store',
            'projects.linear.use',
            'projects.linear.retry',
            'projects.moves.undo',
            'projects.moves.answer',
            'projects.moves.undo-batch',
            'projects.update',
            'projects.close',
            'projects.open',
            'projects.open.undo',
            'projects.pin',
            'projects.unpin',
            'projects.linear.link',
            'projects.linear.unlink',
            'projects.roadmap',
            'projects.files.store',
            'projects.files.destroy',
            'projects.files.restore',
            'projects.decisions.store',
            'projects.decisions.destroy',
            'projects.decisions.undo',
            'projects.decisions.restore',
            'threads.project.update',
            'threads.project.make',
            'threads.project.linear',
            'threads.project.files.retry',
        ],
        'Starts or ends a sandbox for a thread the person is typing; it holds no credential' => [
            'sandbox-warmups.release',
            'sandbox-warmups.store',
        ],
        'Writes, sends or merges on GitHub as the person who clicked, like the pull request menu of a thread; hands out no access' => [
            'reviews.viewed',
            'reviews.comments.save',
            'reviews.comments.delete',
            'reviews.submit',
            'reviews.ask',
            'reviews.merge',
            'reviews.link-issue',
            'reviews.unlink-issue',
            'reviews.self-review',
            'reviews.fixes',
        ],
        'Repository and deployment settings and actions; issues no credential' => [
            'deployments.destroy',
            'deployments.hibernation.update',
            'deployments.rebuild',
            'health.check.refresh',
            'health.refresh',
            'repos.approvals.check',
            'repos.approvals.review',
            'repos.approvals.update',
            'repos.claude-account.update',
            'repos.concerns.draft',
            'repos.config.migrate',
            'repos.config.refresh',
            'repos.dataset.disable',
            'repos.dataset.enable',
            'repos.dataset.retry',
            'repos.destroy',
            'repos.github-accounts.check',
            'repos.manifest.update',
            'repos.rebuild-deployments',
            'repos.rerun-setup',
            'repos.review-deep.update',
            'repos.review-open-prs',
            'repos.runs.retry',
            'repos.sentry-alerts.retry',
            'repos.bulk-store',
            'repos.store',
            'servers.copies.retry',
            'repos.toggle-active',
            'repository-access.check',
            'repos.update',
        ],
        'What a sandbox server runs, for admins only, and a new sandbox for a thread; issues no credential' => [
            'servers.drain.destroy',
            'servers.drain.store',
            'servers.settings.update',
            'threads.rebuild-elsewhere',
        ],
        'Automations of the person; a call address is refused in the controller, the rest issues no credential' => [
            'automations.built-in.update',
            'automations.built-in.sentry-policy.update',
            'automations.destroy',
            'automations.run-now',
            'automations.store',
            'automations.update',
            'automations.memory.update',
            'automations.memory.restore',
            'automations.drafts.start',
            'automations.drafts.skip',
            'automations.adopt',
            'automations.versions.restore',
            'automations.effects.undo',
            'automations.suggestions.accept',
            'automations.suggestions.dismiss',
            'automations.setup.store',
            'automations.proposal.turn-on',
            'automations.proposal.dismiss',
            'automations.reset',
            'automations.duplicate',
            'repos.automation-budget.update',
            'settings.automations.update',
            'settings.digest.update',
        ],
        'Credentials that Yak stores to reach other services; none lets someone in to Yak' => [
            'connections.check',
            'settings.one-password.check',
            'settings.one-password.destroy',
            'settings.one-password.store',
            'threads.secret-requests.approve',
            'threads.secret-requests.decline',
            'threads.secret-requests.look',
            'threads.secrets.destroy',
            'connections.store',
            'connections.update',
            'marketplaces.refresh',
            'marketplaces.store',
            'prompts.preview',
            'prompts.update',
            'settings.claude-accounts.conversation.update',
            'settings.claude-accounts.fallback.update',
            'settings.claude-accounts.rotate',
            'settings.claude-accounts.routes.update',
            'settings.claude-accounts.stand-in.destroy',
            'settings.claude-accounts.stand-in.store',
            'settings.claude-accounts.stopped-reviews.run',
            'settings.claude-accounts.store',
            'settings.claude-accounts.update',
            'settings.dataset-logins.store',
            'settings.dataset-logins.update',
            'settings.linear.update',
            'skills.install',
            'skills.update',
            'skills.upgrade',
        ],
        'Settings of the person or the install; none signs anyone in' => [
            'settings.agents-md.update',
            'settings.writing-style.update',
            'unnamed settings',
            'profile.direct-messages.update',
            'profile.default-thread-visibility.update',
            'settings.limits.reset',
            'settings.limits.update',
            'settings.pr-review.reset',
            'settings.pr-review.update',
            'pr-reviews.suggestions.apply',
            'pr-reviews.suggestions.apply-prompts',
            'pr-reviews.suggestions.dismiss',
            'pr-reviews.suggestions.open-pull-request',
            'settings.notifications.devices.test',
            'settings.notifications.devices.update',
            'settings.notifications.preferences',
            'settings.lists.update',
            'settings.linear-ticket-list.update',
            // Who the person says they are in Linear. It opens no private team there and no thread here.
            'threads.linear-people.pick',
            'settings.thread-list.update',
            'settings.look.update',
            'settings.look.reset',
            'settings.people.update',
            'settings.ssh-keys.refresh',
            'settings.video.logo.destroy',
            'settings.video.reset',
            'settings.video.sample',
            'settings.video.update',
        ],
    ];
}

/**
 * The web routes that change state, and the two GitHub sign-in routes that are GET.
 *
 * @return array<string, LaravelRoute>
 */
function desktopCoverageRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $isGitHubLink = in_array($route->getName(), ['settings.github.connect', 'settings.github.callback'], true);
        $changesState = array_diff($route->methods(), ['GET', 'HEAD']) !== [];

        if (! in_array('web', $route->gatherMiddleware(), true) || str_starts_with($route->uri(), 'api/') || ! ($changesState || $isGitHubLink)) {
            continue;
        }

        $routes[$route->getName() ?? 'unnamed ' . $route->uri()] = $route;
    }

    return $routes;
}

/** @return list<string> */
function desktopCoverageClassified(): array
{
    return [...desktopCoverageRefusedByMiddleware(), ...desktopCoverageRefusedByController(), ...array_merge(...array_values(desktopCoverageAllowed()))];
}

it('decides for every web route that changes state whether a session of a device may use it', function (): void {
    $routes = desktopCoverageRoutes();
    $classified = desktopCoverageClassified();
    $undecided = array_values(array_diff(array_keys($routes), $classified));

    expect($undecided)->toBe([], 'Decide, for each of these: can it let someone sign in as the person, or act as them, after the Mac is removed? If so, give the route the `not.desktop` middleware and list it in desktopCoverageRefusedByMiddleware, or refuse it in the controller with EnsureNotDesktopSession::refuse and list it in desktopCoverageRefusedByController. If not, list it in desktopCoverageAllowed with a reason: ' . implode(', ', $undecided))
        // No route is listed twice or listed after it is gone.
        ->and(array_values(array_diff_assoc($classified, array_unique($classified))))->toBe([])
        ->and(array_values(array_diff($classified, array_keys($routes))))->toBe([]);

    foreach (desktopCoverageRefusedByMiddleware() as $name) {
        expect(in_array('not.desktop', $routes[$name]->gatherMiddleware(), true))->toBeTrue("{$name} lost the not.desktop middleware");
    }
});
