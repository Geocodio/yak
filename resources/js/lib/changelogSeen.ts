/**
 * Set once the changelog page has been shown in this page session. New entries only arrive with a deploy, which
 * reloads the page, so Inertia restoring an older page with `changelogUnread` from history must not bring the dot back.
 */
let hasOpenedChangelog = false;

export function markChangelogOpened(): void {
    hasOpenedChangelog = true;
}

export function isChangelogUnread(changelogUnread: boolean | undefined): boolean {
    return changelogUnread === true && !hasOpenedChangelog;
}
