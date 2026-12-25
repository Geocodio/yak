<?php

namespace App\Services;

use App\Channels\GitHub\GitHubIssue;
use App\DataTransferObjects\ClarificationQuestion;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\Threads\ThreadLiveQuestions;
use App\Support\QuestionAttachments;
use App\Support\TaskPageUrl;

/**
 * The text Yak posts to a task's channel about pending questions. One
 * question in Slack or Linear is asked inline, and so is every question of
 * work asked for on a GitHub issue, whose readers may have no Yak account;
 * anything else links to the questions form on the thread.
 */
class ClarificationMessage
{
    /**
     * The questions form, or null on the GitHub road of a public repository, whose readers need no Yak account.
     * `$onGitHub` defaults to whether the task came from GitHub.
     */
    public static function formLink(YakTask $task, ?bool $onGitHub = null): ?string
    {
        $isGitHubRoad = $onGitHub ?? $task->source === 'github';

        return $isGitHubRoad && Repository::isPublicByName((string) $task->repo) ? null : (TaskPageUrl::for($task, 'questions') ?? route('threads.log'));
    }

    public static function answersInline(YakTask $task): bool
    {
        return count($task->pendingClarificationQuestions()) === 1
            && in_array($task->source, ['slack', 'linear'], true);
    }

    /**
     * Whether a reply in the channel is the answer: the only question's option or words, or any reply to a question Claude waits on live.
     */
    public static function acceptsReply(YakTask $task): bool
    {
        return self::answersInline($task) || ThreadLiveQuestions::isOpen($task);
    }

    public static function asked(YakTask $task, ?bool $onGitHub = null): string
    {
        $questions = $task->pendingClarificationQuestions();

        if ($questions !== [] && GitHubIssue::answeredOn($task) !== null) {
            return self::askedOnIssue($questions);
        }

        if (self::answersInline($task)) {
            $question = $questions[0];
            $numbered = collect($question->options)
                ->map(fn (array $option, int $index): string => ($index + 1) . '. ' . $option['label'] . ($option['description'] !== '' ? ": {$option['description']}" : ''))
                ->implode("\n");

            $text = QuestionAttachments::strip($question->question);

            return "{$text}\n{$numbered}\n\nReply with a number, or write your own answer.";
        }

        $headers = collect($questions)->map(fn ($question): string => $question->header)->implode(', ');
        $link = self::formLink($task, $onGitHub);

        if (count($questions) === 1) {
            return "I have a question before I can continue: {$headers}. " . ($link === null ? 'Answer it in Yak.' : "Answer it here: {$link}");
        }

        return 'I have ' . count($questions) . " questions before I can continue: {$headers}. " . ($link === null ? 'Answer them in Yak.' : "Answer them here: {$link}");
    }

    /**
     * @param  list<ClarificationQuestion>  $questions
     */
    private static function askedOnIssue(array $questions): string
    {
        $asked = array_map(fn (ClarificationQuestion $question): string => '**' . trim(QuestionAttachments::strip($question->question)) . "**\n\n" . collect($question->options)
            ->map(fn (array $option, int $index): string => ($index + 1) . ". **{$option['label']}**" . ($option['description'] !== '' ? ": {$option['description']}" : ''))
            ->implode("\n"), $questions);
        $reply = count($questions) === 1 ? 'Comment `/yak 1` to pick an option, or `/yak` and your own answer.' : 'Comment `/yak` and your answers.';

        return implode("\n\n", [...$asked, $reply]);
    }

    public static function pointToForm(YakTask $task, ?bool $onGitHub = null): string
    {
        $count = count($task->pendingClarificationQuestions());
        $link = self::formLink($task, $onGitHub);

        if ($link === null) {
            return match (true) {
                $count === 0 => 'Please answer in Yak.',
                $count === 1 => 'Please answer the question in Yak.',
                default => "There are {$count} questions, so please answer them together in Yak.",
            };
        }

        return match (true) {
            $count === 0 => "Please answer on the thread: {$link}",
            $count === 1 => "Please answer the question on the form: {$link}",
            default => "There are {$count} questions, so please answer them together on the form: {$link}",
        };
    }

    public static function reminder(YakTask $task): string
    {
        return "Still waiting on an answer.\n\n" . self::asked($task);
    }
}
