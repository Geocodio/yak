<?php

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\ProjectFile;
use App\Models\Thread;
use App\Services\Projects\ProjectFiles;
use App\Services\SharedFiles\MarkdownDocument;
use App\Support\ServedFile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProjectFileController extends Controller
{
    use AnswersProjectActions;

    public function __construct(private readonly ProjectFiles $files) {}

    public function store(Request $request, Project $project): RedirectResponse
    {
        $maxFiles = (int) config('yak.attachments.max_files');
        $maxKilobytes = (int) config('yak.attachments.max_file_kb');
        Validator::make($request->all(), [
            'files' => ['required', 'array', 'max:' . $maxFiles],
            'files.*' => ['file', "max:{$maxKilobytes}"],
        ], [
            'files.max' => "Add up to {$maxFiles} files at a time.",
            'files.*.max' => 'A file can have ' . intdiv($maxKilobytes, 1024) . ' MB at most.',
            'files.*' => 'This file did not arrive. Try again.',
        ])->validate();

        foreach ((array) $request->file('files') as $upload) {
            $names[] = $this->files->upload($project, $upload, $this->person($request))->name;
        }

        return $this->done(count($names ?? []) === 1 ? "{$names[0]} is in the project now." : count($names ?? []) . ' files are in the project now.');
    }

    /**
     * The bytes of one version, with the same headers and sandbox that a shared file of a thread gets.
     */
    public function show(Request $request, Project $project, ProjectFile $file): BinaryFileResponse|StreamedResponse
    {
        $this->assertOpen($request, $project, $file);
        abort_if($file->removed_at !== null, 404);
        $path = ProjectFiles::pathOf($file, $request->integer('version') ?: $file->current_version) ?? abort(404);

        if ($request->boolean('download')) {
            return ServedFile::response($path, $file->name, false);
        }

        if (MarkdownDocument::isMarkdown($file->name)) {
            $html = File::size($path) > MarkdownDocument::MAX_FORMATTED_BYTES ? MarkdownDocument::tooLarge($file->name) : MarkdownDocument::render(File::get($path), $file->name);

            return ServedFile::streamed($html, $file->name, true, ['Content-Type' => 'text/html; charset=utf-8', 'Content-Security-Policy' => 'sandbox allow-scripts']);
        }

        if (! ServedFile::isInlineSafe($file->name) && File::size($path) <= MarkdownDocument::MAX_FORMATTED_BYTES && mb_check_encoding(File::get($path), 'UTF-8')) {
            return ServedFile::response($path, $file->name, true, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return ServedFile::response($path, $file->name, ServedFile::isInlineSafe($file->name));
    }

    public function destroy(Request $request, Project $project, ProjectFile $file): RedirectResponse
    {
        $this->assertOpen($request, $project, $file);
        $this->files->remove($file);

        return $this->done("{$file->name} is out of the project.", route('projects.files.restore', [$project, $file]));
    }

    public function restore(Request $request, Project $project, ProjectFile $file): RedirectResponse
    {
        $this->assertOpen($request, $project, $file);
        $this->files->restore($file);

        return $this->done("{$file->refresh()->name} is back.");
    }

    private function assertOpen(Request $request, Project $project, ProjectFile $file): void
    {
        $user = $this->person($request);
        abort_unless($file->project_id === $project->id && $this->files->canOpen($user, $file), 404);

        // A file that went out because its thread turned private again belongs to who can see that thread.
        abort_if($file->removed_at !== null && $file->thread_id !== null && Thread::query()->withoutVisibilityScope()->visibleTo($user)->whereKey($file->thread_id)->doesntExist(), 404);
    }
}
