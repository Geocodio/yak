<?php

namespace App\Http\Resources;

use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Support\LineDiff;

/**
 * The card of a thread the settings check stopped: what changed, where it came from, and whether this person may accept
 * or reset it. A thread in its parent's sandbox shows the parent's stop and sends the person there, since the parent
 * owns the sandbox. Mirrored by `SettingsStop` in resources/js/types/threads.ts.
 *
 * @phpstan-type SettingsStopProp array{
 *     variant: 'self'|'branch'|'main',
 *     file: string,
 *     defaultBranch: string,
 *     at: string|null,
 *     isChangedInSession: bool,
 *     changedByStep: array{toolUseId: string, isInOtherThread: bool, label: string|null}|null,
 *     changedInCommit: array{sha: string, message: string, branch: string, url: string}|null,
 *     mainChangedIn: array{prNumber: int|null, title: string, mergedAt: string|null}|null,
 *     diff: list<array{type: 'add'|'remove'|'context'|'gap', text: string}>|null,
 *     addedAllowRules: list<string>,
 *     changesMoreThanAllowRules: bool,
 *     contentHash: string|null,
 *     canAccept: bool,
 *     acceptBlockedReason: 'put_back'|'turns_auto_mode_off'|'turns_hooks_off'|'too_large'|'other_file'|'unreadable'|'baseline_unknown'|'branch_commit'|'main_changed'|null,
 *     canReset: bool,
 *     isCheckingAccess: bool,
 *     resetBlockedReason: 'branch_commit'|'shared_sandbox'|null,
 *     ownerThread: array{id: string, title: string, url: string}|null,
 *     answerers: list<array{id: ?int, name: string, firstName: string, initials: string, avatarUrl: ?string, colour: ?int}>,
 * }
 */
final class SettingsStopData
{
    /**
     * @return SettingsStopProp|null
     */
    public static function for(Thread $thread, User $viewer): ?array
    {
        if (! SettingsBaseline::changedOnce($thread)) {
            return null;
        }

        $owner = SettingsBaseline::owner($thread);
        $isShared = $owner->id !== $thread->id;
        $stop = $owner->settings_stop;
        $inspection = $stop['inspection'] ?? null;
        $variant = in_array($inspection['variant'] ?? null, ['branch', 'main'], true) ? $inspection['variant'] : 'self';
        // Without the file's content (a stop from before Yak kept it), the card has no diff and nothing to accept.
        $contentHash = SettingsBaseline::stopHash($stop);
        $hasContent = $stop !== null && $contentHash !== null;
        $compared = SettingsBaseline::comparedContent($owner);
        // A diff from anything but the content the session compares against would show a change nobody made.
        $hasDiff = $hasContent && ! ($stop['isRedacted'] ?? false) && SettingsBaseline::knowsComparedContent($owner);

        $acceptBlockedReason = match (true) {
            $variant === 'branch' => 'branch_commit',
            $variant === 'main' => 'main_changed',
            default => SettingsBaseline::acceptBlockedReason($owner),
        };
        $resetBlockedReason = match (true) {
            $isShared => 'shared_sandbox',
            $variant === 'branch' => 'branch_commit',
            default => null,
        };

        $canAnswer = HoldAnswerers::canAnswer($owner, $viewer);
        $person = PersonRefData::resolver($owner);

        return [
            'variant' => $variant,
            'file' => self::displayFile($stop['file'] ?? null),
            'defaultBranch' => (string) ($owner->hasRepository() ? Repository::query()->where('slug', $owner->repo)->value('default_branch') : null) ?: 'main',
            'at' => $stop['at'] ?? $owner->settings_changed_at?->toIso8601String() ?? $thread->settings_changed_at?->toIso8601String(),
            'isChangedInSession' => $stop['isChangedInSession'] ?? true,
            'changedByStep' => ($stop['toolUseId'] ?? null) === null ? null : ['toolUseId' => $stop['toolUseId'], 'isInOtherThread' => $stop['threadId'] !== $thread->id, 'label' => $stop['stepLabel'] ?? null],
            'changedInCommit' => $inspection['changedInCommit'] ?? null,
            'mainChangedIn' => $inspection['mainChangedIn'] ?? null,
            'diff' => $hasDiff ? LineDiff::changes($compared, $stop['content']) : null,
            'addedAllowRules' => $hasDiff ? SettingsBaseline::addedAllowRules($compared, $stop['content']) : [],
            'changesMoreThanAllowRules' => $hasDiff && SettingsBaseline::changesMoreThanAllowRules($compared, $stop['content']),
            'contentHash' => $contentHash,
            'canAccept' => $canAnswer && ! $isShared && $hasContent && $acceptBlockedReason === null,
            'acceptBlockedReason' => $acceptBlockedReason,
            'canReset' => $canAnswer && $resetBlockedReason === null,
            'isCheckingAccess' => ! $canAnswer && HoldAnswerers::isCheckingAccessOf($owner, $viewer),
            'resetBlockedReason' => $resetBlockedReason,
            'ownerThread' => $isShared ? ['id' => (string) $owner->getRouteKey(), 'title' => (string) $owner->title, 'url' => route('threads.show', $owner)] : null,
            'answerers' => array_values(array_filter(array_map(fn (User $user): ?array => $person($user), HoldAnswerers::people($owner)))),
        ];
    }

    /** A settings file as the repository names it; a user settings file keeps only its name. */
    private static function displayFile(?string $file): string
    {
        return match (true) {
            $file === null, SettingsBaseline::isProjectFile($file) => SettingsBaseline::PROJECT_FILE,
            str_ends_with($file, '/.claude/settings.local.json') => '.claude/settings.local.json',
            default => basename($file),
        };
    }
}
