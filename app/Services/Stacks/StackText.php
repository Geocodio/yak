<?php

namespace App\Services\Stacks;

use App\Models\PendingSteeringMessage;
use Illuminate\Support\Str;

/**
 * Text that Yak writes for Claude in the name of a person ({@see PendingSteeringMessage::NAMED_SOURCES}): reports,
 * messages, new tries and the test of all parts of a stack, and the runs of an automation. The person did not write it,
 * so a page never shows the text itself, only the line that says what it is.
 */
final class StackText
{
    /** How the text of a new try starts. */
    public const string RERUN = 'Run the work of this sub-thread again.';

    /** How the text of the test of all parts starts. */
    public const string JOINT_TEST = 'Every pull request of the plan';

    /** How the text that goes on with a thread after a person answered a connection card starts and ends. */
    private const string CONNECTION_READY = 'The connection ';

    /** The text that goes on with a thread after a person linked their GitHub account. */
    private const string GITHUB_LINKED = 'The person linked their GitHub account, so `gh` now acts as them. Go on with the work.';

    /** How the text that goes on with a thread after a person shared a key, or did not, starts. */
    private const string SECRET_READY = 'The key ';

    private const string SECRET_DECLINED = 'The person did not share the key ';

    /** How the text that goes on with a thread after a repository it needed was connected starts and ends. */
    private const string REPOSITORY_CONNECTED_END = ' is now connected to Yak. Continue the request that needed it.';

    /** How the text that goes on with a thread after its pull requests were merged starts, and what follows the named work. */
    private const string AFTER_MERGE = 'The pull requests of this thread are merged. Still to do in this thread: ';

    private const string AFTER_MERGE_END = "\n\nDo this now. First merge the default branch into your branch in each repository you change, so the next pull request holds only the new work. Before you end, call set_remaining_work again with what comes after this work, or with an empty text when nothing does. When there is nothing you can start now, for example because it waits for a deploy or a person, say so in one or two sentences and end your turn.";

    /** How the text of an automation run starts. */
    private const string AUTOMATION_RUN = 'This is a run of the automation "';

    public static function connectionReady(string $connection): string
    {
        return self::CONNECTION_READY . $connection . ' is ready. Go on with the work.';
    }

    public static function gitHubLinked(): string
    {
        return self::GITHUB_LINKED;
    }

    /**
     * @param  list<string>  $missing
     */
    public static function secretReady(string $variable, array $missing = []): string
    {
        return self::SECRET_READY . $variable . ' is ready: every new command has it as an environment variable.' . ($missing === [] ? '' : ' There was no value for ' . implode(', ', $missing) . '.') . ' Go on with the work.';
    }

    public static function secretDeclined(string $variable): string
    {
        return self::SECRET_DECLINED . $variable . '. Go on without it, and say what you could not do.';
    }

    public static function repositoryConnected(string $repository): string
    {
        return $repository . self::REPOSITORY_CONNECTED_END;
    }

    public static function afterMerge(string $remainingWork): string
    {
        return self::AFTER_MERGE . $remainingWork . self::AFTER_MERGE_END;
    }

    /**
     * The text only picks the line. That Yak wrote it at all is decided by the source of the message, never by its words,
     * which a person can type too.
     */
    public static function line(string $text): string
    {
        return match (true) {
            str_starts_with($text, self::AUTOMATION_RUN) => 'Run of the automation “' . Str::before(Str::after($text, self::AUTOMATION_RUN), '". Yak started it') . '”',
            str_starts_with($text, self::RERUN) => 'New try of this sub-thread',
            str_starts_with($text, self::JOINT_TEST) => 'Test of all parts together',
            str_starts_with($text, self::CONNECTION_READY) && str_ends_with($text, ' is ready. Go on with the work.') => 'A connection is ready',
            str_starts_with($text, self::SECRET_READY) && str_contains($text, ' is ready: every new command') => 'A key is ready',
            str_starts_with($text, self::SECRET_DECLINED) => 'A key was declined',
            $text === self::GITHUB_LINKED => 'GitHub is linked',
            str_ends_with($text, self::REPOSITORY_CONNECTED_END) => 'A repository is connected',
            str_starts_with($text, self::AFTER_MERGE) => 'Continues after the merge: ' . Str::before(Str::after($text, self::AFTER_MERGE), self::AFTER_MERGE_END),
            str_starts_with($text, '[Note from ') => 'Note about a sub-thread',
            preg_match('/^\[Message from agent thread "([^"\n]+)"/', $text, $match) === 1 => "Message from {$match[1]}",
            str_starts_with($text, StackMessenger::UNNAMED_FRAME) => 'Message from another thread',
            default => 'Results from sub-threads',
        };
    }
}
