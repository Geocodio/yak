<?php

namespace App\Support;

use Illuminate\Http\Request;
use Throwable;

/**
 * What a phone's embedded web view may reach. Everything else answers 404 to an embed session.
 */
final class AppEmbedRoutes
{
    /** Where the embed session lives at most, whatever the idle lifetime says. */
    public const SESSION_HOURS = 12;

    /** The only target paths a hand-off code may be bound to. */
    private const PATH_PATTERNS = [
        '#^/app/embed/threads/[A-Za-z0-9]{8}$#D',
        '#^/app/embed/deployments$#D',
        '#^/app/embed/deployments/[A-Za-z0-9]{8}$#D',
        '#^/app/embed/pr-reviews$#D',
        '#^/app/embed/pr-reviews/[A-Za-z0-9._-]{1,100}(?:/[A-Za-z0-9._-]{1,100})?/\d{1,10}$#D',
    ];

    /**
     * Route names an embed session may call: the thread page, its reads (an agent's log included; stopping agents stays native) and the card actions, and the read-only Deployments and PR review pages. The phone token
     * already does all of this through the app API, and the native composer stays the only sender of messages.
     *
     * @var list<string>
     */
    public const ALLOWED = [
        'app.embed.threads.show',

        // Deployments and PR reviews are read-only views. Their write actions (rebuild, destroy, hibernation, share
        // link, manifest, re-run a review) stay off the list on purpose, even where the phone's token could do the
        // same through the app API.
        'app.embed.deployments.index',
        'app.embed.deployments.show',
        'app.embed.pr-reviews.index',
        'app.embed.pr-reviews.show',
        'pr-reviews.for-pr.runs.log',

        'threads.events.index',
        'threads.events.show',
        'threads.local-turns',
        'threads.runs.log',
        'threads.tasks.log',
        'threads.agents.log',
        'threads.step-images.show',
        'threads.co-owner.candidates',
        'threads.stack.show',
        'threads.reopen',
        'shared-files.show',
        'shared-files.raw',
        // The picture and the link of a file that Claude gave the project.
        'projects.files.show',
        'tasks.pr-images.show',
        'task-attachments.show',
        'artifacts.viewer',
        // Walkthrough videos, screenshots and their thumbnails: the signed file and the public image of an artifact.
        'artifacts.show',
        'artifacts.public',
        // The line pills of a review: public images that show nothing about a pull request.
        'review-pills.show',
        'threads.pull-requests.show',
        // The card that asks the owner of a private thread to publish the commits that wait.
        'threads.pull-request.store',

        'threads.clarification-answers.store',
        'threads.open-questions.answer',
        'threads.open-questions.dismiss',
        'threads.repository-answer.store',
        'threads.co-owner.approve',
        'threads.co-owner.request-changes',
        'threads.co-owner.reject',
        'threads.co-owner.withdraw',
        'threads.co-owner.check-access',
        'threads.co-owner.tag',
        'threads.co-owner.decline',
        'threads.access-requests.approve',
        'threads.access-requests.decline',
        'threads.retry',
        'threads.continue-work.retry',
        'threads.continue-work.skip',
        'threads.cancel',
        'threads.move',
        'threads.setup-and-continue',
        'threads.request-review',
        'threads.retry-render',
        // The buttons of the recording card.
        'threads.stop',
        'threads.walkthrough.skip-filming',
        'threads.run-next',
        'threads.rerun',
        'threads.continue',
        'threads.restore.retry',
        'threads.seen',
        'threads.shared-files.team-share',
        'threads.pull-requests.fix',
        'threads.ci.rerun',
        'threads.ci.sync-branch',
        'threads.ci.refresh',
        'threads.usage-limit.check',
        'threads.account.update',
        'threads.claude.try-now',
        'threads.plan.start',
        'threads.plan.parts.update',
        'threads.plan.parts.destroy',
        'threads.plan.parts.retry',
        'threads.checklist.update',
        'automations.toggle',
        'threads.connection-requests.decide',
        // The card that asks a person for a key, and taking a shared key back: each checks who may.
        'threads.secret-requests.approve',
        'threads.secret-requests.look',
        'threads.secret-requests.decline',
        'threads.secrets.destroy',
        // The cards of a held step, of a settings change and of what Claude may do: each checks who may answer.
        'threads.holds.answer',
        'threads.settings.accept',
        'threads.settings.reset',
        'threads.allowances.destroy',
    ];

    /** The one allowed route without a name: the framework's channel authorization endpoint. */
    public const BROADCAST_AUTH_URI = 'broadcasting/auth';

    /**
     * Same-host check first (no control characters, no `//`, no backslash), then no `.` or `..` segment, then one of
     * the fixed patterns, so a fragment, a query, percent-encoding and dot segments never match. Last, the router
     * must resolve the path to an allowed `app/embed/` page: a pattern whose route does not exist yet is refused.
     */
    public static function isEmbedPath(string $path): bool
    {
        if (preg_match('/[\x00-\x20\x7f]/', $path) === 1 || preg_match('#^/(?![/\\\\])#', $path) !== 1) {
            return false;
        }

        if (preg_match('#/\.{1,2}(/|$)#', $path) === 1) {
            return false;
        }

        foreach (self::PATH_PATTERNS as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return self::resolvesToAllowedPage($path);
            }
        }

        return false;
    }

    private static function resolvesToAllowedPage(string $path): bool
    {
        try {
            $route = app('router')->getRoutes()->match(Request::create($path));
        } catch (Throwable) {
            return false;
        }

        return str_starts_with($route->uri(), 'app/embed/') && in_array($route->getName(), self::ALLOWED, true);
    }
}
