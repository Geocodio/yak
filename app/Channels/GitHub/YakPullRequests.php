<?php

namespace App\Channels\GitHub;

use App\Enums\TaskMode;
use App\Models\ThreadRepository;
use App\Models\YakTask;

/**
 * Recognises Yak's own pull requests. Yak opens them as the person who started the work, so the author alone
 * does not tell: a pull request is Yak's when the bot authored it or when a thread (not one that only links a person's pull request) or a task that opened it records its URL. A review task records the URL of the pull request it reviews, so it does not count; neither does a task that targets or only started from a person's pull request: `pr_opened_at` is set only when Yak opens or adopts the pull request on its own branch.
 */
class YakPullRequests
{
    public static function isYaks(string $repoFullName, int $number, string $authorLogin): bool
    {
        if (strcasecmp($authorLogin, app(AppService::class)->appBotLogin()) === 0) {
            return true;
        }

        $url = strtolower("https://github.com/{$repoFullName}/pull/{$number}");

        return ThreadRepository::query()->withoutGlobalScopes()->where('pull_request_opened_by_yak', true)->whereRaw('LOWER(pull_request_url) = ?', [$url])->exists()
            || YakTask::query()->withoutGlobalScopes()->where('mode', '!=', TaskMode::Review)->where('targets_external_pr', false)->whereNotNull('pr_opened_at')->whereRaw('LOWER(pr_url) = ?', [$url])->exists();
    }
}
