<?php

namespace App\Services\Stacks;

/**
 * Text that Yak writes for Claude in the threads of a stack (source `stack`): reports, messages, new tries and the test
 * of all parts. It runs in the name of the person who asked, but they did not write it, so a page never shows the text
 * itself, only the line that says what it is.
 */
final class StackText
{
    /** How the text of a new try starts. */
    public const string RERUN = 'Run the work of this sub-thread again.';

    /** How the text of the test of all parts starts. */
    public const string JOINT_TEST = 'Every pull request of the plan';

    public static function line(string $text): string
    {
        return match (true) {
            str_starts_with($text, self::RERUN) => 'New try of this sub-thread',
            str_starts_with($text, self::JOINT_TEST) => 'Test of all parts together',
            str_starts_with($text, '[Note from ') => 'Note about a sub-thread',
            preg_match('/^\[Message from agent thread "([^"\n]+)"/', $text, $match) === 1 => "Message from {$match[1]}",
            default => 'Results from sub-threads',
        };
    }
}
