<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Models\Thread;
use App\Services\Threads\StepImages;
use App\Support\ServedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * One image a tool returned to Claude, for people who can read the thread.
 */
class ThreadStepImageController extends Controller
{
    public function __invoke(Thread $thread, string $image): BinaryFileResponse
    {
        abort_unless(Gate::allows('view', $thread), 404);

        $disk = Storage::disk('artifacts');
        $path = StepImages::path($thread, $image);
        abort_unless($disk->exists($path), 404);

        return ServedFile::response($disk->path($path), $image, true, ['Cache-Control' => 'private, max-age=86400']);
    }
}
