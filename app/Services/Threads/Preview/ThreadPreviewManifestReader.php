<?php

namespace App\Services\Threads\Preview;

use App\DataTransferObjects\PreviewManifest;
use App\DataTransferObjects\ThreadPreviewManifestResult;
use App\Models\Thread;
use App\Services\RepositoryConfigParser;
use App\Services\Threads\Api\TimeLimit;
use App\Services\Threads\Contracts\SandboxManager;

/**
 * Reads `.yak/preview.yml` from the primary repository's checkout inside the
 * thread's sandbox. Extra repositories never contribute.
 */
class ThreadPreviewManifestReader
{
    public function __construct(
        private SandboxManager $sandboxes,
        private RepositoryConfigParser $parser,
    ) {}

    /**
     * @param  int|null  $limitSeconds  ends the read at this limit inside the sandbox (TimeLimit) when set
     */
    public function read(Thread $thread, ?int $limitSeconds = null): ThreadPreviewManifestResult
    {
        $command = ['cat', $this->workspacePath($thread) . '/.yak/preview.yml'];
        $result = $limitSeconds === null
            ? $this->sandboxes->exec($thread, $command)
            : $this->sandboxes->exec($thread, TimeLimit::command($limitSeconds, $command), null, [], TimeLimit::hostSeconds($limitSeconds));

        if ($result->failed()) {
            return ThreadPreviewManifestResult::missing();
        }

        $parsed = $this->parser->parse('preview.yml', $result->output());

        if ($parsed['errors'] !== []) {
            return ThreadPreviewManifestResult::invalid(implode('; ', $parsed['errors']));
        }

        return ThreadPreviewManifestResult::found(PreviewManifest::fromArray($parsed['data']));
    }

    /** The primary repository's checkout inside the sandbox, without a trailing slash. */
    public function workspacePath(Thread $thread): string
    {
        $path = $thread->primaryRepository()->value('sandbox_path')
            ?? (string) config('yak.sandbox.workspace_path', '/workspace');

        return rtrim((string) $path, '/');
    }
}
