<?php

namespace App\Mcp;

use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Stacks\StackResultBatcher;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;

/**
 * The text a tool returns about other threads: redacted, cut at 32 KB, and marked when it carries a limited thread's words.
 */
class ThreadText
{
    private const int MAX_BYTES = 32 * 1024;

    public static function answer(string $text, ?Thread $source = null, ?Thread $reader = null): string
    {
        $text = SecretRedactor::redact($text);
        $text = strlen($text) <= self::MAX_BYTES ? $text : mb_strcut($text, 0, self::MAX_BYTES) . "\n[Cut at 32 KB.]";

        return $source !== null && $reader !== null ? StackResultBatcher::marked($source, $reader, $text) : $text;
    }

    /**
     * The links of the pull requests of a thread and its sub-threads.
     */
    public static function pullRequests(Thread $thread): string
    {
        $family = Thread::query()->withoutGlobalScopes()->whereKey($thread->id)->orWhere('root_thread_id', $thread->id)->select('id');

        return ThreadRepository::query()->whereIn('thread_id', $family)->whereNotNull('pull_request_url')->orderBy('id')->pluck('pull_request_url')->unique()->implode(', ');
    }

    public static function oneLine(string $text): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $text)), 160);
    }
}
