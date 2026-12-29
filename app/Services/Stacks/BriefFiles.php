<?php

namespace App\Services\Stacks;

use App\Enums\ThreadSandboxState;
use App\Exceptions\StackRuleViolation;
use App\Models\Artifact;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\YakTask;
use App\Services\Threads\IdeaPages;
use App\Services\Threads\Secrets\ThreadSecrets;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;

/**
 * The shared files that a brief names. The sub-thread gets a copy of each one as an attachment of its first message, so
 * who can read a file does not change. Only single names pass, never a folder: a file for a public repository can end up
 * in public.
 */
final class BriefFiles
{
    public const string DESCRIPTION = 'Files from your shared folder that the sub-thread needs, such as a mockup or a zip with images: the exact name of each one. It gets a copy of each. Only what is in this list goes along, never the whole folder. When the sub-thread works in a public repository, a file can end up in public: name only what may be public.';

    private const string NAME = '/^[A-Za-z0-9_][A-Za-z0-9._ -]*$/';

    /**
     * @return list<string>
     *
     * @throws StackRuleViolation with the sentence that tells Claude what to change
     */
    public static function names(mixed $files): array
    {
        if ($files === null) {
            return [];
        }

        $names = is_array($files) ? array_values(array_unique($files, SORT_REGULAR)) : [$files];
        $most = (int) config('yak.attachments.max_files');

        foreach ($names as $name) {
            if (! is_string($name) || preg_match(self::NAME, $name) !== 1) {
                throw new StackRuleViolation('files takes the exact names of single files in your shared folder, not a path, a folder or a pattern.');
            }
        }

        if (count($names) > $most) {
            throw new StackRuleViolation("A thread can get at most {$most} files. Put more of them in one zip.");
        }

        /** @var list<string> $names */
        return $names;
    }

    /** The brief with the files that went with it, for the records of what a thread sent. The files stand first: a record can cut a long text. */
    public static function withNames(Thread $child): string
    {
        $names = $child->brief_files ?? [];

        return ($names === [] ? '' : 'Files: ' . implode(', ', $names) . "\n\n") . $child->brief;
    }

    /**
     * Copies the files to the task of the sub-thread. Called by the job that starts it, because a file written in this
     * turn is still in the sandbox of the parent only.
     *
     * @return array{attachmentIds: list<int>, missing: list<string>} what could not come along, each with its reason
     */
    public function copyTo(Thread $child, Thread $parent, YakTask $task): array
    {
        $copied = $this->copy($child->brief_files ?? [], $parent, $task);

        // Read after the copy, which first saves what the parent wrote in this turn.
        // The first text that the brief names counts, as in ThreadIdeaBuildsData.
        $name = $parent->is_idea ? collect($child->brief_files ?? [])->first(fn (string $file): bool => IdeaPages::isRequest($file)) : null;
        $request = $name === null ? null : collect(IdeaPages::requestsOf($parent))->firstWhere('filename', $name);

        if ($request !== null) {
            $child->forceFill(['idea_request' => $request->filename, 'idea_request_version' => $request->currentVersion()])->save();
        }

        return $copied;
    }

    /**
     * Copies files from the shared folder of `$parent` to the task of another thread.
     *
     * @param  list<string>  $names  checked by {@see names()}
     * @return array{attachmentIds: list<int>, missing: list<string>} what could not come along, each with its reason
     */
    public function copy(array $names, Thread $parent, YakTask $task): array
    {
        if ($names === []) {
            return ['attachmentIds' => [], 'missing' => []];
        }

        if ($parent->sandbox_state === ThreadSandboxState::Running) {
            rescue(fn () => app(ThreadArtifacts::class)->collectShared($parent, $names, ThreadTurns::activeTurn($parent), waitSeconds: 10));
        }

        // A start that failed after this step runs it again.
        TaskAttachment::query()->withoutGlobalScopes()->where('yak_task_id', $task->id)->whereNull('thread_turn_message_id')->whereNull('thread_note_id')->get()->each->delete();

        $disk = Storage::disk('artifacts');
        $limit = (int) config('yak.attachments.max_file_kb') * 1024;
        $attachmentIds = [];
        $missing = [];

        foreach ($names as $name) {
            $file = Artifact::query()->shared()->whereIn('yak_task_id', $parent->tasks()->withoutGlobalScopes()->select('id'))->where('filename', $name)->latest('id')->first();
            $path = (string) $file?->disk_path;

            if ($file === null || ! $disk->exists($path)) {
                $missing[] = "{$name} (not in the shared folder)";
            } elseif ($disk->size($path) > $limit) {
                $missing[] = "{$name} (over " . Number::fileSize($limit) . ')';
            } elseif (app(ThreadSecrets::class)->bringsUnknownKey($content = (string) $disk->get($path), $parent, $task->thread)) {
                $missing[] = "{$name} (holds a key that a person shared with this thread)";
            } elseif (app(ThreadSecrets::class)->mayHideUnknownKey($content, $parent, $task->thread)) {
                $missing[] = "{$name} (neither text nor a picture, so Yak cannot check it for the keys of this thread)";
            } else {
                $copy = TaskAttachment::storeContent($name, $content, $disk->mimeType($path) ?: 'application/octet-stream', ['yak_task_id' => $task->id]);
                // The brief points at the file by this exact name, which passed names().
                $copy->update(['original_name' => $name]);
                $attachmentIds[] = $copy->id;
            }
        }

        return ['attachmentIds' => $attachmentIds, 'missing' => $missing];
    }

    /**
     * @param  list<int>  $attachmentIds
     */
    public static function bind(array $attachmentIds, ThreadTurnMessage $message): void
    {
        TaskAttachment::query()->withoutGlobalScopes()->whereKey($attachmentIds)->update(['thread_turn_message_id' => $message->id]);
    }
}
