<?php

namespace App\Services\Threads;

use App\Models\Thread;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Copies of the images a tool returned to Claude, so a step can show them after the file changed or its sandbox went
 * away. A file is named after its content, so the same image is kept once per thread. `yak:prune-step-images` deletes
 * each copy by age.
 */
class StepImages
{
    public const DIRECTORY = 'step-images';

    public const NAME_PATTERN = '[0-9a-f]{64}\.(?:png|jpg|gif|webp)';

    private const EXTENSIONS = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];

    /**
     * Keeps the images in the tool results of a runner line. Data that is not a raster image is left out: the bytes come
     * from the sandbox and are served to a browser.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, non-empty-list<array{url: string, width: int, height: int}>> by tool use id
     */
    public function keep(Thread $thread, array $line): array
    {
        $content = ($line['type'] ?? null) === 'user' ? ($line['message']['content'] ?? null) : null;
        $kept = [];

        foreach (is_array($content) ? $content : [] as $block) {
            if (! is_array($block) || ($block['type'] ?? null) !== 'tool_result' || ! is_string($block['tool_use_id'] ?? null) || ! is_array($block['content'] ?? null)) {
                continue;
            }

            foreach ($block['content'] as $part) {
                $data = is_array($part) && ($part['type'] ?? null) === 'image' ? ($part['source']['data'] ?? null) : null;
                $image = is_string($data) ? $this->store($thread, (string) base64_decode($data, true)) : null;

                if ($image !== null) {
                    $kept[$block['tool_use_id']][] = $image;
                }
            }
        }

        return $kept;
    }

    public static function path(Thread $thread, string $name): string
    {
        return self::directory($thread) . '/' . $name;
    }

    public function deleteThread(Thread $thread): void
    {
        Storage::disk('artifacts')->deleteDirectory(self::directory($thread));
    }

    private static function directory(Thread $thread): string
    {
        return self::DIRECTORY . '/' . $thread->id;
    }

    /**
     * @return array{url: string, width: int, height: int}|null
     */
    private function store(Thread $thread, string $bytes): ?array
    {
        $size = $bytes === '' ? false : @getimagesizefromstring($bytes);
        $extension = $size === false ? null : (self::EXTENSIONS[$size[2]] ?? null);

        if ($size === false || $extension === null || $size[0] < 1 || $size[1] < 1) {
            return null;
        }

        $name = hash('sha256', $bytes) . '.' . $extension;

        // A step without its picture is better than a thread that stops, so a full disk only leaves a log line.
        if (! rescue(fn () => Storage::disk('artifacts')->put(self::path($thread, $name), $bytes), false)) {
            Log::channel('yak')->warning('An image of a step could not be kept', ['thread_id' => $thread->id]);

            return null;
        }

        return ['url' => route('threads.step-images.show', [$thread, $name], absolute: false), 'width' => $size[0], 'height' => $size[1]];
    }
}
