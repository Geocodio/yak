<?php

namespace Database\Seeders\Redesign;

use App\Models\Artifact;
use App\Models\TaskAttachment;
use App\Models\Thread;
use App\Models\ThreadWalkthrough;
use App\Models\VideoMetric;
use App\Models\YakTask;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * Small generated files for the demo: pictures, pages and a short clip, written to the artifacts disk.
 */
trait MakesDemoFiles
{
    /**
     * A flat picture with a title, as PNG bytes.
     *
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function picture(string $title, int $width = 480, int $height = 270): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 246, 244, 250));
        imagefilledrectangle($image, 24, 24, $width - 24, 64, (int) imagecolorallocate($image, 122, 90, 200));
        imagefilledrectangle($image, 24, 88, $width - 24, 128, (int) imagecolorallocate($image, 226, 222, 238));
        imagefilledrectangle($image, 24, 144, (int) ($width * 0.6), 184, (int) imagecolorallocate($image, 226, 222, 238));
        imagestring($image, 5, 36, 36, $title, (int) imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * An email attachment shown in the text as `[Image #1]`.
     */
    private function inlinePicture(YakTask $task, string $title): TaskAttachment
    {
        return TaskAttachment::storeContent('invite-dialog.png', $this->picture($title), 'image/png', ['yak_task_id' => $task->id, 'reference' => 'Image #1']);
    }

    private function sharedPage(YakTask $task, string $filename, string $title, string $body): Artifact
    {
        $path = "{$task->id}/shared/{$filename}";
        $html = "<!doctype html><html><head><meta charset=\"utf-8\"><title>{$title}</title></head><body style=\"font-family:sans-serif;max-width:32rem;margin:2rem auto;padding:0 1.25rem\"><h1>{$title}</h1>{$body}</body></html>";
        Storage::disk('artifacts')->put($path, $html);

        return Artifact::factory()->shared($filename)->create(['yak_task_id' => $task->id, 'disk_path' => $path, 'size_bytes' => strlen($html), 'created_at' => now()]);
    }

    /**
     * A recorded walkthrough: a three second clip, its still picture and the chapter list.
     */
    private function walkthrough(Thread $thread, YakTask $task, int $anchorSequence): void
    {
        $directory = "{$task->id}/walkthrough";
        $thumbnail = Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'thumbnail', 'role' => 'thumbnail', 'filename' => 'walkthrough.png', 'disk_path' => "{$directory}/walkthrough.png"]);
        Storage::disk('artifacts')->put($thumbnail->disk_path, $this->picture('Invite a teammate'));
        $thumbnail->forceFill(['size_bytes' => Storage::disk('artifacts')->size($thumbnail->disk_path)])->save();

        $clipPath = Storage::disk('artifacts')->path("{$directory}/walkthrough.mp4");
        Storage::disk('artifacts')->makeDirectory($directory);
        $isClipMade = Process::run(['ffmpeg', '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc=duration=3:size=320x180:rate=15', '-pix_fmt', 'yuv420p', $clipPath])->successful();
        $cut = Artifact::factory()->videoCut()->create([
            'yak_task_id' => $task->id, 'disk_path' => "{$directory}/walkthrough.mp4", 'width' => 320, 'height' => 180, 'size_bytes' => $isClipMade ? (int) filesize($clipPath) : 0,
        ]);
        $chapters = Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'chapters', 'role' => 'chapters', 'filename' => 'chapters.json', 'disk_path' => "{$directory}/chapters.json"]);
        Storage::disk('artifacts')->put($chapters->disk_path, json_encode([['title' => 'Open the invite dialog', 'startSeconds' => 0], ['title' => 'Send an invite', 'startSeconds' => 1.5]], JSON_THROW_ON_ERROR));
        VideoMetric::factory()->create(['yak_task_id' => $task->id, 'artifact_id' => $cut->id, 'duration_seconds' => 3.0]);
        Artifact::factory()->screenshot()->create(['yak_task_id' => $task->id, 'caption' => 'The invite dialog', 'filename' => 'dialog.png', 'disk_path' => "{$directory}/dialog.png"]);
        Storage::disk('artifacts')->put("{$directory}/dialog.png", $this->picture('Invite dialog'));
        ThreadWalkthrough::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'number' => 1, 'anchor_sequence' => $anchorSequence, 'duration_seconds' => 3.0, 'chapters' => [['title' => 'Open the invite dialog', 'startSeconds' => 0], ['title' => 'Send an invite', 'startSeconds' => 1.5]]]);
    }
}
