<?php

namespace App\Console\Commands;

use App\Services\Threads\StepImages;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Goes by the age of the image and not by the state of its thread: time never closes a thread, so an open one would keep
 * its images forever.
 */
#[Signature('yak:prune-step-images')]
#[Description('Delete the kept images of steps past the retention window')]
class PruneStepImagesCommand extends Command
{
    public function handle(): int
    {
        $days = max(1, (int) config('yak.threads.step_image_retention_days'));
        $cutoff = now()->subDays($days)->getTimestamp();
        $disk = Storage::disk('artifacts');
        $pruned = 0;

        foreach ($disk->directories(StepImages::DIRECTORY) as $directory) {
            foreach ($disk->files($directory) as $file) {
                if ($disk->lastModified($file) < $cutoff && $disk->delete($file)) {
                    $pruned++;
                }
            }

            // Removes the folder only when it is empty, so an image written meanwhile stays.
            @rmdir($disk->path($directory));
        }

        $this->components->info("Pruned {$pruned} image(s) of steps older than {$days} days.");

        return self::SUCCESS;
    }
}
