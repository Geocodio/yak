<?php

namespace App\Http\Resources;

use App\Models\Repository;
use App\Models\Thread;

/**
 * What the Preview tab needs to offer notes on the running app: whether the thread's repository lets Yak add its
 * nonce to the app's script policy, and which repository's settings name that switch. Null while the install setting
 * is off, so a page without the feature carries no prop and runs no query.
 */
final class ThreadAppNotesData
{
    /**
     * @return array{policyRewrite: bool, repositorySlug: ?string}|null
     */
    public static function for(Thread $thread): ?array
    {
        if (! config('yak.threads.app_notes')) {
            return null;
        }

        $repository = Repository::query()->where('slug', $thread->repo)->first(['slug', 'preview_notes_policy_rewrite_enabled']);

        return [
            'policyRewrite' => (bool) $repository?->preview_notes_policy_rewrite_enabled,
            'repositorySlug' => $repository?->slug,
        ];
    }
}
