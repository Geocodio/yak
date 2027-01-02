<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\ConnectionAccess;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Jobs\CreatePullRequestJob;
use App\Jobs\RenderVideoJob;
use App\Jobs\RenderWalkthroughJob;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadArtifacts;
use App\Services\Threads\ThreadShowChanged;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('artifacts');
    Queue::fake();
    $this->withoutVite();
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->owner->id]);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
});

/** The turn-end collection of a sandbox whose `.yak-artifacts` folder holds these files. */
function collectCaptureFolder(Thread $thread, array $files, ?TaskRun $run = null): void
{
    $source = sys_get_temp_dir() . '/yak-shared-' . bin2hex(random_bytes(8));

    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname("{$source}/.yak-artifacts/{$name}"));
        File::put("{$source}/.yak-artifacts/{$name}", $content);
    }

    $archive = Process::run(['tar', '-cf', '-', '-C', $source, '.yak-artifacts'])->output();
    File::deleteDirectory($source);

    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result('', '', 0));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result(strlen($archive) . "\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode($archive)));

    app(ThreadArtifacts::class)->collect($thread, $run);
}

function putSharedFile(YakTask $task, string $name, string $content = 'data'): Artifact
{
    Storage::disk('artifacts')->put("{$task->id}/shared/{$name}", $content);

    return Artifact::factory()->shared($name)->create(['yak_task_id' => $task->id, 'disk_path' => "{$task->id}/shared/{$name}"]);
}

describe('collection', function () {
    it('records the shared folder as shared files, outside the screenshot cap, the render jobs and the sandbox cleanup', function () {
        ThreadEvent::factory()->create(['thread_id' => $this->thread->id, 'sequence' => 7]);
        $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id]);
        $shared = ['shared/report.html' => '<h1>Hi</h1>', 'shared/video.mp4' => 'mp4'];

        foreach (range(1, 6) as $index) {
            $shared["shared/chart-{$index}.png"] = "png{$index}";
        }

        collectCaptureFolder($this->thread, $shared + ['screenshots/form.png' => 'screenshot'], $run);

        $files = $this->task->artifacts()->shared()->get();
        expect($files->pluck('filename')->sort()->values()->all())->toBe(['chart-1.png', 'chart-2.png', 'chart-3.png', 'chart-4.png', 'chart-5.png', 'chart-6.png', 'report.html', 'video.mp4'])
            ->and($files->every(fn (Artifact $file) => strlen($file->public_id) === 26 && $file->type === 'file' && $file->anchor_sequence === 7 && ! $file->shared_with_team && $file->task_run_id === $run->id))->toBeTrue()
            ->and($this->task->artifacts()->role('screenshot')->pluck('filename')->all())->toBe(['form.png'])
            ->and(Storage::disk('artifacts')->exists("{$this->task->id}/shared/report.html"))->toBeTrue()
            ->and(collect(app(SandboxManager::class)->calls)->pluck('arguments.command.2')->last())->toContain("find '/workspace/.yak-artifacts' -mindepth 1 -maxdepth 1 ! -name shared");
        Queue::assertNotPushed(RenderVideoJob::class);
        Queue::assertNotPushed(RenderWalkthroughJob::class);
    });

    it('keeps one link per file and records each change as a version at the event it happened', function () {
        ThreadEvent::factory()->create(['thread_id' => $this->thread->id, 'sequence' => 3]);
        collectCaptureFolder($this->thread, ['shared/report.html' => '<h1>One</h1>']);
        $file = $this->task->artifacts()->shared()->sole();

        expect($file->task_run_id)->toBeNull();

        ThreadEvent::factory()->create(['thread_id' => $this->thread->id, 'sequence' => 9]);
        $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id]);

        foreach (['<h1>One</h1>', '<h1>Two</h1>', '<h1>Two</h1>', '<h1>Three, longer</h1>'] as $content) {
            collectCaptureFolder($this->thread, ['shared/report.html' => $content], $run);
        }

        $versions = $file->refresh()->versions;
        expect($this->task->artifacts()->shared()->count())->toBe(1)
            ->and($file->anchor_sequence)->toBe(3)
            ->and($versions->pluck('version')->all())->toBe([2, 3])
            ->and($versions->pluck('anchor_sequence')->all())->toBe([9, 9])
            ->and($versions->pluck('task_run_id')->all())->toBe([$run->id, $run->id])
            ->and(Storage::disk('artifacts')->get($file->disk_path))->toBe('<h1>Three, longer</h1>');
    });

    it('adds a hash to a file saved before hashes existed without calling it a change', function () {
        $file = putSharedFile($this->task, 'old.csv', 'x');

        collectCaptureFolder($this->thread, ['shared/old.csv' => 'x']);

        expect($file->refresh()->content_hash)->toBe(md5('x'))
            ->and($file->versions()->count())->toBe(0);
    });

    it('keeps earlier shared files when a later turn shares another and records anew', function () {
        $earlier = putSharedFile($this->task, 'report.html');
        Storage::disk('artifacts')->put("{$this->task->id}/script.json", 'old');
        Artifact::create(['yak_task_id' => $this->task->id, 'type' => 'file', 'role' => 'script', 'filename' => 'script.json', 'disk_path' => "{$this->task->id}/script.json", 'size_bytes' => 3]);

        collectCaptureFolder($this->thread, ['script.json' => 'new', 'manifest.json' => json_encode(['version' => 3]), 'shared/second.csv' => 'c,d']);

        expect($this->task->artifacts()->shared()->orderBy('id')->pluck('filename')->all())->toBe(['report.html', 'second.csv'])
            ->and(Storage::disk('artifacts')->exists($earlier->disk_path))->toBeTrue()
            ->and($this->task->artifacts()->role('script')->count())->toBe(1);
    });

    it('keeps shared files out of the pull request body', function () {
        config()->set('yak.channels.github.installation_id', 77);
        Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main']);
        $task = YakTask::factory()->create(['repo' => 'acme/web', 'branch_name' => 'yak/census', 'pr_url' => 'https://github.com/acme/web/pull/9', 'pr_number' => 9, 'result_summary' => 'Summary']);
        $screenshot = Artifact::create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'form.png', 'disk_path' => "{$task->id}/form.png", 'size_bytes' => 1]);
        $shared = putSharedFile($task, 'chart.png');

        $github = $this->mock(GitHubAppService::class);
        $github->shouldReceive('findOpenPullRequestForBranch')->once()->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9']);
        $captured = null;
        $this->mock(PullRequestBodyUpdater::class)->shouldReceive('setSectionsUsing')->once()->withArgs(buildsSections(function (string $repo, int $number, array $sections) use (&$captured) {
            $captured = $sections[PullRequestBodySections::SCREENSHOTS] ?? '';

            return true;
        }))->andReturn([PullRequestBodySections::SCREENSHOTS]);

        (new CreatePullRequestJob($task, refreshOnly: true))->handle($github);

        expect($captured)->toContain((string) $screenshot->refresh()->publicUrl())->not->toContain('chart.png')->not->toContain($shared->public_id);
    });

    it('lists shared files with their fields on the thread page and never walkthrough files', function () {
        $report = putSharedFile($this->task, 'report.html');
        $report->update(['anchor_sequence' => 4, 'shared_with_team' => true]);
        $report->versions()->create(['version' => 2, 'content_hash' => 'a', 'anchor_sequence' => 9]);

        foreach (['screenshot', 'script', 'manifest', 'shot', 'still', 'voiceover', 'cut', 'thumbnail', 'raw'] as $role) {
            Artifact::create(['yak_task_id' => $this->task->id, 'type' => 'file', 'role' => $role, 'filename' => "{$role}.bin", 'disk_path' => "{$role}.bin", 'size_bytes' => 1]);
        }

        $this->actingAs($this->owner)->get("/threads/{$this->thread->public_id}")->assertInertia(fn (Assert $page) => $page
            ->has('sharedFiles', 1)
            ->where('sharedFiles.0.id', $report->public_id)
            ->where('sharedFiles.0.name', 'report.html')
            ->where('sharedFiles.0.kind', 'report')
            ->where('sharedFiles.0.sizeBytes', 2048)
            ->where('sharedFiles.0.sharedWithTeam', true)
            ->where('sharedFiles.0.anchorSequence', 4)
            ->where('sharedFiles.0.url', route('shared-files.show', $report->public_id))
            ->where('sharedFiles.0.versions.0.version', 2)
            ->where('sharedFiles.0.versions.0.anchorSequence', 9)
            ->where('sharedFiles.0.updatedAt', fn ($at) => $at !== null));
    });
});

describe('access to files/{publicId}', function () {
    beforeEach(function () {
        $this->file = putSharedFile($this->task, 'report.html', '<h1>Report</h1>');
        $this->stranger = User::factory()->create();
    });

    it('opens for a thread reader in a frame and a response that run scripts in an opaque origin', function () {
        $reader = User::factory()->create();
        ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $reader->id]);
        $this->actingAs($reader)->get("/files/{$this->file->public_id}")->assertOk();

        $viewer = $this->actingAs($this->owner)->get("/files/{$this->file->public_id}")->assertOk()->assertSee('report.html')->getContent();
        $raw = $this->actingAs($this->owner)->get("/files/{$this->file->public_id}/raw")->assertOk()->assertHeader('Content-Security-Policy', 'sandbox allow-scripts');

        expect($viewer)->toContain('sandbox="allow-scripts"')->not->toContain('allow-same-origin')
            ->and($raw->headers->get('Cache-Control'))->toContain('no-cache');
    });

    it('offers a person without access to ask for it, and keeps the file itself hidden', function () {
        $this->actingAs($this->stranger)->get("/files/{$this->file->public_id}")->assertForbidden()->assertDontSee($this->file->filename);
        $this->actingAs($this->stranger)->get('/files/' . str_repeat('0', 26))->assertNotFound();
        $this->actingAs($this->stranger)->get("/files/{$this->file->public_id}/raw")->assertNotFound();
    });

    it('shows the file alone to any signed-in person once it is shared, with no thread title or link', function () {
        $this->file->update(['shared_with_team' => true]);
        $this->thread->update(['title' => 'Secret layoff plan']);

        $this->actingAs($this->stranger)->get("/files/{$this->file->public_id}")->assertOk()
            ->assertSee('Shared with the team')->assertDontSee('Secret layoff plan')->assertDontSee("/threads/{$this->thread->public_id}");
        $raw = $this->actingAs($this->stranger)->get("/files/{$this->file->public_id}/raw")->assertOk();

        expect((string) file_get_contents($raw->baseResponse->getFile()->getPathname()))->toBe('<h1>Report</h1>');
    });

    it('opens a team link only for people who can open the repository of the file', function (bool $hasThread) {
        askGitHubWhoOpensRepositories();
        $repository = Repository::factory()->create();
        $member = User::factory()->create();
        letOpen($repository, RepositoryPermission::Read, $member);
        $task = YakTask::factory()->create(['repo' => $repository->slug, 'thread_id' => $hasThread ? Thread::factory()->create(['repo' => $repository->slug, 'visibility' => ThreadVisibility::Private])->id : null]);
        $file = putSharedFile($task, 'team.csv');

        if (! $hasThread) {
            $this->actingAs($member)->get("/files/{$file->public_id}/raw")->assertNotFound();
        }

        $file->update(['shared_with_team' => true]);

        $this->actingAs($member)->get("/files/{$file->public_id}/raw")->assertOk();
        $this->actingAs($this->stranger)->get("/files/{$file->public_id}/raw")->assertNotFound();
    })->with(['a file of a thread' => [true], 'a file of a task without a thread' => [false]]);

    it('shows media inline with its type and downloads other files', function (string $name, string $type, string $disposition) {
        $file = putSharedFile($this->task, $name, 'bytes');
        $get = fn (string $path) => $this->actingAs($this->owner)->get("/files/{$file->public_id}{$path}")->assertOk();

        $shown = $get('');

        expect($shown->headers->get('Content-Type'))->toContain($type)
            ->and($shown->headers->get('Content-Disposition'))->toStartWith($disposition)
            ->and($get('/raw')->headers->get('Content-Disposition'))->toStartWith($disposition)
            ->and($get('/raw?download=1')->headers->get('Content-Disposition'))->toStartWith('attachment');
    })->with([
        ['chart.png', 'image/png', 'inline'],
        ['demo.mp4', 'video/mp4', 'inline'],
        ['demo.webm', 'video/webm', 'inline'],
        ['notes.pdf', 'application/pdf', 'inline'],
        ['results.csv', 'text/csv', 'attachment'],
    ]);

    it('sends a guest to sign in and serves no file whose bytes are gone or that is not a shared file', function () {
        $this->file->update(['shared_with_team' => true]);
        $this->get("/files/{$this->file->public_id}")->assertRedirect();

        Storage::disk('artifacts')->delete($this->file->disk_path);
        $this->actingAs($this->owner)->get("/files/{$this->file->public_id}")->assertNotFound();

        $shot = Artifact::factory()->screenshot()->create(['yak_task_id' => $this->task->id, 'public_id' => str_repeat('a', 26), 'shared_with_team' => true]);
        Storage::disk('artifacts')->put($shot->disk_path, 'png');
        $this->actingAs($this->owner)->get("/files/{$shot->public_id}")->assertNotFound();
    });
});

describe('team share toggle', function () {
    beforeEach(function () {
        $this->file = putSharedFile($this->task, 'report.html');
        $this->url = "/threads/{$this->thread->public_id}/files/{$this->file->public_id}/team-share";
    });

    it('lets the owner of a private thread share a file with the team and take it back', function () {
        $before = ThreadShowChanged::key($this->thread->id);
        $this->actingAs($this->owner)->putJson($this->url, ['shared' => true])->assertOk()->assertJson(['sharedWithTeam' => true]);
        // Another key makes the other open pages read the file again.
        expect(ThreadShowChanged::key($this->thread->id))->not->toBe($before);
        expect($this->file->fresh()->shared_with_team)->toBeTrue()
            ->and($this->file->fresh()->shared_at)->not->toBeNull();

        $this->actingAs($this->owner)->putJson($this->url, ['shared' => false])->assertOk();
        expect($this->file->fresh()->shared_with_team)->toBeFalse()
            ->and($this->file->fresh()->shared_at)->toBeNull();
    });

    it('refuses the other people of a private thread and a file of another thread', function () {
        $reader = User::factory()->create();
        ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $reader->id]);
        $other = putSharedFile(YakTask::factory()->create(['thread_id' => Thread::factory()->create()->id]), 'other.html');

        $this->actingAs($reader)->putJson($this->url, ['shared' => true])->assertForbidden();
        $this->actingAs(User::factory()->create())->putJson($this->url, ['shared' => true])->assertNotFound();
        $this->actingAs($this->owner)->putJson("/threads/{$this->thread->public_id}/files/{$other->public_id}/team-share", ['shared' => true])->assertNotFound();

        expect($this->file->fresh()->shared_with_team)->toBeFalse()
            ->and($other->fresh()->shared_with_team)->toBeFalse();
    });

    it('lets a teammate on a team thread share a file', function () {
        $this->thread->update(['visibility' => ThreadVisibility::Team]);

        $this->actingAs(User::factory()->create())->putJson($this->url, ['shared' => true])->assertOk();

        expect($this->file->fresh()->shared_with_team)->toBeTrue();
    });

    it('keeps the files of a thread that read a sensitive connection with the people who may use it', function () {
        $stranger = User::factory()->create();
        $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
        $connection->users()->attach($this->owner->id);
        ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id, 'first_used_by_user_id' => $this->owner->id]);

        $this->actingAs($this->owner)->putJson($this->url, ['shared' => true])->assertStatus(422);
        expect($this->file->fresh()->shared_with_team)->toBeFalse();

        $this->file->update(['shared_with_team' => true]);
        $this->actingAs($stranger)->get("/files/{$this->file->public_id}")->assertForbidden();
        $this->actingAs($this->owner)->get("/files/{$this->file->public_id}")->assertOk();

        $connection->update(['access' => ConnectionAccess::Everyone]);
        $this->actingAs($stranger)->get("/files/{$this->file->public_id}")->assertOk();
    });
});

it('tells Claude where to save shared files', function () {
    expect(YakPromptBuilder::threadSystemPrompt($this->task, $this->thread))
        ->toContain('SHARED FILES')->toContain('.yak-artifacts/shared/')->toContain('Do not mention the folder path')->toContain('900px')->toContain('no localStorage')->toContain('image syntax only for image files');
});
