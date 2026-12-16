<?php

namespace App\Channels\GitHub;

use App\Enums\TaskMode;
use App\Models\ThreadRepository;
use App\Models\YakTask;

/**
 * Recognises Yak's own pull requests. Yak opens them as the person who started the work, so the author alone
 * does not tell: a pull request is Yak's when the bot authored it or when a thread (not one that only links a person's pull request) or a task that opened it records its URL. A review task records the URL of the pull request it reviews, so it does not count; neither does a task that targets a person's pull request.
 */
class YakPullRequests
{
    public static function isYaks(string $repoFullName, int $number, string $authorLogin): bool
    {
        if (strcasecmp($authorLogin, app(AppService::class)->appBotLogin()) === 0) {
            return true;
        }

        $url = strtolower("https://github.com/{$repoFullName}/pull/{$number}");

        return ThreadRepository::query()->where('pull_request_opened_by_yak', true)->whereRaw('LOWER(pull_request_url) = ?', [$url])->exists()
            || YakTask::query()->where('mode', '!=', TaskMode::Review)->where('targets_external_pr', false)->whereRaw('LOWER(pr_url) = ?', [$url])->exists();
    }
}
