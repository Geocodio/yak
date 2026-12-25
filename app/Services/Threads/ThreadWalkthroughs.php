<?php

namespace App\Services\Threads;

use App\Models\Artifact;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\ThreadWalkthrough;
use App\Models\VideoMetric;
use App\Models\YakTask;
use App\Services\WalkthroughPrSection;
use App\Support\Tasks\VideoRenderStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Numbers a thread's recordings. A new recording copies the one before it into
 * an archive first, so each version keeps playing where it was made in the
 * thread. The live artifacts stay in place until the new render replaces them,
 * so an open pull request never links to a missing video.
 */
class ThreadWalkthroughs
{
    /** @var array<string, string> Live role => the role of its archived copy */
    public const array ARCHIVED_ROLES = ['cut' => 'archived_cut', 'thumbnail' => 'archived_thumbnail', 'screenshot' => 'archived_screenshot'];

    /** What a render makes of a recording. */
    public const array RENDERED_ROLES = ['cut', 'thumbnail', 'chapters', 'preview'];

    /** Role of the footage => its role once a walkthrough without a video took over before the render was done. */
    public const array WAITING_ROLES = ['script' => 'waiting_script', 'manifest' => 'waiting_manifest', 'shot' => 'waiting_shot', 'voiceover' => 'waiting_voiceover'];

    /**
     * With `$keepsFootage` the walkthrough before this one still waits for its render: its footage is set aside for
     * the render job, which hands the video to it with {@see finishLateRender()}.
     */
    public function beginRecording(Thread $thread, YakTask $task, bool $keepsFootage = false): ThreadWalkthrough
    {
        // All or nothing: a half-done archive would be archived again by the next recording.
        return DB::transaction(function () use ($thread, $task, $keepsFootage): ThreadWalkthrough {
            $archived = $this->archiveCurrent($thread, $task, $keepsFootage);

            if ($keepsFootage && $archived !== null) {
                foreach (self::WAITING_ROLES as $role => $waitingRole) {
                    // The `file` type keeps it out of every lookup that selects live media by type.
                    $task->artifacts()->where('role', $role)->update(['role' => $waitingRole, 'type' => 'file', 'thread_walkthrough_id' => $archived->id]);
                }

                $this->moveManifestAside($task, $archived);
            }

            return ThreadWalkthrough::query()->create([
                'thread_id' => $thread->id,
                'yak_task_id' => $task->id,
                'number' => $this->nextNumber($thread),
                'anchor_sequence' => ThreadEvent::query()->where('thread_id', $thread->id)->max('sequence'),
            ]);
        });
    }

    /**
     * The next recording writes its own `manifest.json` at the same place. The other footage stays where it is: the
     * next recording has none, and a render that already runs still reads it there.
     */
    private function moveManifestAside(YakTask $task, ThreadWalkthrough $walkthrough): void
    {
        $manifest = $task->artifacts()->where('role', self::WAITING_ROLES['manifest'])->where('thread_walkthrough_id', $walkthrough->id)->first();

        if ($manifest === null || ! Storage::disk('artifacts')->exists((string) $manifest->disk_path)) {
            return;
        }

        $path = "{$task->id}/walkthroughs/{$walkthrough->number}/manifest.json";
        Storage::disk('artifacts')->copy((string) $manifest->disk_path, $path);
        $manifest->update(['disk_path' => $path]);
    }

    /**
     * Whether the newest recording of the task still gets its video: it has a script newer than the last cut, and its
     * render has not failed.
     */
    public function isRenderDue(YakTask $task): bool
    {
        $scriptId = $task->artifacts()->where('role', 'script')->max('id');

        return $scriptId !== null
            && $scriptId > (int) $task->artifacts()->where('role', 'cut')->max('id')
            && VideoRenderStatus::for($task)->state !== VideoRenderStatus::Failed;
    }

    /**
     * The render that just stored its cut and thumbnail on the task belongs to a walkthrough that is no longer the
     * current one: they move there, and the footage that waited for it goes.
     *
     * @param  array<int, array{title: string, startSeconds: float}>  $chapters
     */
    public function finishLateRender(ThreadWalkthrough $walkthrough, YakTask $task, float $durationSeconds, array $chapters): void
    {
        $walkthrough->artifacts()->whereIn('role', [self::ARCHIVED_ROLES['cut'], self::ARCHIVED_ROLES['thumbnail']])->delete();

        foreach (['cut', 'thumbnail'] as $role) {
            foreach ($task->artifacts()->where('role', $role)->get() as $artifact) {
                $this->archive($artifact, $walkthrough, self::ARCHIVED_ROLES[$role]);
            }
        }

        $walkthrough->update([
            'duration_seconds' => $durationSeconds,
            'chapters' => array_values(array_map(fn (array $chapter): array => ['title' => $chapter['title'], 'startSeconds' => $chapter['startSeconds']], $chapters)),
        ]);

        foreach ($task->artifacts()->whereIn('role', [...self::RENDERED_ROLES, 'voiceover', ...array_values(self::WAITING_ROLES)])->get() as $artifact) {
            Storage::disk('artifacts')->delete((string) $artifact->disk_path);
            $artifact->delete();
        }

        ThreadPageRevision::bump($walkthrough->thread_id);
    }

    public function current(Thread $thread): ?ThreadWalkthrough
    {
        return ThreadWalkthrough::query()->where('thread_id', $thread->id)->whereNull('archived_at')->orderByDesc('number')->first();
    }

    public function nextNumber(Thread $thread): int
    {
        return (int) ThreadWalkthrough::query()->where('thread_id', $thread->id)->max('number') + 1;
    }

    /**
     * The last thread event at the moment a recording made before numbering existed was stored.
     */
    public function sequenceAt(Thread $thread, ?\DateTimeInterface $recordedAt): ?int
    {
        if ($recordedAt === null) {
            return null;
        }

        $sequence = ThreadEvent::query()->where('thread_id', $thread->id)->where('created_at', '<=', $recordedAt)->max('sequence');

        return $sequence === null ? null : (int) $sequence;
    }

    private function archiveCurrent(Thread $thread, YakTask $task, bool $keepsFootage): ?ThreadWalkthrough
    {
        $current = $this->current($thread);
        $artifacts = $task->artifacts()->whereIn('role', array_keys(self::ARCHIVED_ROLES))->orderBy('id')->get();

        if ($artifacts->isEmpty() && ! $keepsFootage) {
            $current?->delete();

            return null;
        }

        $walkthrough = $current ?? ThreadWalkthrough::query()->create([
            'thread_id' => $thread->id,
            'yak_task_id' => $task->id,
            'number' => $this->nextNumber($thread),
            'anchor_sequence' => $this->sequenceAt($thread, $artifacts->first()?->created_at),
        ]);

        foreach (self::ARCHIVED_ROLES as $role => $archivedRole) {
            foreach ($artifacts->where('role', $role) as $artifact) {
                $this->archive($artifact, $walkthrough, $archivedRole);
            }
        }

        $walkthrough->update([
            'duration_seconds' => VideoMetric::query()->where('yak_task_id', $task->id)->where('status', VideoMetric::STATUS_RENDERED)->latest('id')->value('duration_seconds'),
            'chapters' => array_map(
                fn (array $chapter): array => ['title' => $chapter['title'], 'startSeconds' => $chapter['startSeconds']],
                WalkthroughPrSection::chaptersForTask($task),
            ),
            'archived_at' => now(),
        ]);

        return $walkthrough;
    }

    /**
     * The copy's `file` type keeps it out of every lookup that selects live media by type.
     */
    private function archive(Artifact $artifact, ThreadWalkthrough $walkthrough, string $archivedRole): void
    {
        $disk = Storage::disk('artifacts');

        if (! $disk->exists((string) $artifact->disk_path)) {
            return;
        }

        $filename = "walkthrough-{$walkthrough->number}-{$artifact->filename}";
        $path = "{$artifact->yak_task_id}/walkthroughs/{$walkthrough->number}/{$artifact->filename}";

        $disk->copy((string) $artifact->disk_path, $path);

        Artifact::query()->create([
            'yak_task_id' => $artifact->yak_task_id,
            'thread_walkthrough_id' => $walkthrough->id,
            'type' => 'file',
            'role' => $archivedRole,
            'filename' => $filename,
            'disk_path' => $path,
            'size_bytes' => $artifact->size_bytes,
            'caption' => $artifact->caption,
        ]);
    }
}
