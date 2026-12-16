<?php

namespace App\Channels\GitHub;

use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\TaskLogger;
use Illuminate\Http\Client\RequestException;

/**
 * Decides who a pull request opens as. The person who started the work is the author when they have a usable
 * GitHub user token; otherwise the Yak bot opens it and the person is assigned.
 */
class PullRequestAuthor
{
    /** The person behind a thread, or null for automation work. */
    public static function forThread(Thread $thread): ?User
    {
        return $thread->isOfAutomation() ? null : $thread->rootThread()->creator;
    }

    /** The person behind a task, or null for automation work. */
    public static function forTask(YakTask $task): ?User
    {
        if ($task->thread !== null) {
            return self::forThread($task->thread);
        }

        return $task->rootTask()->startedBy;
    }

    /**
     * Runs `$create` with the person's token, falling back to the bot (a null token) when GitHub refuses it.
     *
     * @param  callable(?string): array<string, mixed>  $create
     * @return array{pull: array<string, mixed>, asPerson: bool}
     */
    public function open(?User $person, callable $create, ?YakTask $logTo = null): array
    {
        $token = $person === null ? null : app(GitHubUserTokens::class)->for($person);

        if ($person !== null && $token !== null) {
            try {
                return ['pull' => $create($token), 'asPerson' => true];
            } catch (RequestException $exception) {
                $status = $exception->response->status();

                if (! in_array($status, [401, 403, 404], true)) {
                    throw $exception;
                }

                if ($status === 401) {
                    app(GitHubUserTokens::class)->forgetIfStill($person, $token);
                }
            }
        }

        $pull = $create(null);

        if ($person !== null && $logTo !== null && isset($pull['number'])) {
            TaskLogger::info($logTo, $person->github_id === null
                ? 'Opened as Yak. Link GitHub in Settings to open pull requests as you.'
                : 'Opened as Yak. Link GitHub again in Settings to open pull requests as you.');
        }

        return ['pull' => $pull, 'asPerson' => false];
    }

    /** Assigns the person to a pull request the bot opened, as best effort. */
    public function assignWhenOpenedByBot(AppService $github, ?User $person, bool $asPerson, int $installationId, string $fullName, int $number): void
    {
        if ($asPerson || $person === null || $person->github_login === null || $person->github_login === '') {
            return;
        }

        try {
            $github->assignIfAllowed($installationId, $fullName, $number, $person->github_login);
        } catch (\Throwable) {
            // Assigning is a courtesy; the pull request is already open.
        }
    }
}
