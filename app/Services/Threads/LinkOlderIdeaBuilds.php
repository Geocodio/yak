<?php

namespace App\Services\Threads;

use App\Enums\TaskMode;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\YakTask;
use App\Support\AttachmentReferences;
use Illuminate\Support\Facades\Storage;

/**
 * Links the builds that were started from an idea before a thread kept its idea: a change of the same owner whose
 * request is exactly a kept version of one of the idea's texts. Safe to run again.
 */
class LinkOlderIdeaBuilds
{
    public function __invoke(): void
    {
        Thread::query()->withoutGlobalScopes()->where('is_idea', true)->whereNull('parent_thread_id')->whereNotNull('owner_user_id')->chunkById(100, function ($ideas): void {
            foreach ($ideas as $idea) {
                $this->link($idea);
            }
        });
    }

    private function link(Thread $idea): void
    {
        $requestByText = [];

        foreach (IdeaPages::requestsOf($idea) as $request) {
            foreach ($this->textsOf($request) as $version => $text) {
                $requestByText[$this->plain($text)] = ['idea_request' => (string) $request->filename, 'idea_request_version' => $version];
            }
        }

        unset($requestByText['']);

        if ($requestByText === []) {
            return;
        }

        $threads = Thread::query()->withoutGlobalScopes()->whereNull('parent_thread_id')->whereNull('idea_thread_id')->where('is_idea', false)
            ->where('owner_user_id', $idea->owner_user_id)->where('created_at', '>=', $idea->created_at);

        foreach (YakTask::query()->withoutGlobalScopes()->whereIn('thread_id', $threads->select('id'))->where('mode', TaskMode::Fix)->select(['id', 'thread_id', 'description'])->lazyById(200) as $task) {
            $request = $requestByText[$this->plain((string) $task->description)] ?? null;

            if ($request !== null) {
                Thread::query()->withoutGlobalScopes()->whereKey($task->thread_id)->toBase()->update(['idea_thread_id' => $idea->id, ...$request]);
            }
        }
    }

    /** @return array<int, string> the kept texts by version */
    private function textsOf(Artifact $request): array
    {
        $disk = Storage::disk('artifacts');
        $current = $request->currentVersion();
        $texts = [];

        foreach ($request->kept_from_version === null ? [] : range($request->kept_from_version, $current) as $version) {
            if ($disk->exists($request->versionPath($version))) {
                $texts[$version] = (string) $disk->get($request->versionPath($version));
            }
        }

        if ((string) $request->disk_path !== '' && $disk->exists((string) $request->disk_path)) {
            $texts[$current] = (string) $disk->get((string) $request->disk_path);
        }

        return $texts;
    }

    /** The form adds a mark for each file that came along, and a browser sends its own line ends. */
    private function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', AttachmentReferences::stripFromText($text)));
    }
}
