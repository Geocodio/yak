<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Enums\ConnectionAccess;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadSharedFilesData;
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
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ArtifactPersister;
use App\Services\PullRequestBodySections;
use App\Services\PullRequestBodyUpdater;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use App\YakPromptBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('artifacts');
    Queue::fake();
    $this->withoutVite();
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->owner = User::factory()->create();
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->owner->id]);
    $this->task = YakTask::factory()->create(['thread_id' => $this->thread->id]);
});

/** Queues the sandbox answers for a `.yak-artifacts` folder holding the given files. */
function queueSandboxFolder(FakeSandboxManager $sandboxes, array $files): void
{
    $source = sys_get_temp_dir() . '/yak-shared-' . uniqid();

    foreach ($files as $name => $content) {
        File::ensureDirectoryExists(dirname("{$source}/.yak-artifacts/{$name}"));
        File::put("{$source}/.yak-artifacts/{$name}", $content);
    }

    $archive = Process::run(['tar', '-cf', '-', '-C', $source, '.yak-artifacts'])->output();
    File::deleteDirectory($source);

    $sandboxes->queueExecResult(Process::result('', '', 0));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result(strlen($archive) . "\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode($archive)));
}

function pngWithSeed(int $seed): string
{
    $image = imagecreatetruecolor(16, 16);
    for ($x = 0; $x < 16; $x++) {
        for ($y = 0; $y < 16; $y++) {
            $value = ($x * 16 + $y * $seed * 7) % 256;
            imagesetpixel($image, $x, $y, imagecolorallocate($image, $value, ($value * $seed) % 256, 255 - $value));
        }
    }
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function putSharedFile(YakTask $task, string $name, string $content = 'data'): Artifact
{
    Storage::disk('artifacts')->put("{$task->id}/shared/{$name}", $content);

    return Artifact::factory()->shared($name)->create([
        'yak_task_id' => $task->id,
        'disk_path' => "{$task->id}/shared/{$name}",
    ]);
}

describe('collection', function () {
    it('maps the shared folder to the shared role with a public id and no typed side effects', function () {
        queueSandboxFolder($this->sandboxes, ['shared/report.html' => '<h1>Hi</h1>', 'shared/video.mp4' => 'mp4', 'shared/chart.png' => 'png']);
        ThreadEvent::factory()->create(['thread_id' => $this->thread->id, 'sequence' => 7]);

        app(ThreadArtifacts::class)->collect($this->thread);

        $files = $this->task->artifacts()->shared()->get();
        expect(ArtifactPersister::SUBDIRECTORY_ROLES['shared'])->toBe('shared')
            ->and($files->pluck('filename')->sort()->values()->all())->toBe(['chart.png', 'report.html', 'video.mp4'])
            ->and($files->every(fn (Artifact $file) => strlen($file->public_id) === 26 && $file->type === 'file' && $file->anchor_sequence === 7 && ! $file->shared_with_team))->toBeTrue()
            ->and(Storage::disk('artifacts')->exists("{$this->task->id}/shared/report.html"))->toBeTrue();
        Queue::assertNotPushed(RenderVideoJob::class);
        Queue::assertNotPushed(RenderWalkthroughJob::class);
    });

    it('keeps every shared image outside the screenshot cap and the walkthrough', function () {
        $files = ['shared/c0.png' => pngWithSeed(1)];
        foreach (range(1, 6) as $index) {
            $files["shared/chart-{$index}.png"] = pngWithSeed($index + 1);
        }
        queueSandboxFolder($this->sandboxes, $files + ['screenshots/form.png' => pngWithSeed(9)]);

        app(ThreadArtifacts::class)->collect($this->thread);

        expect($this->task->artifacts()->shared()->count())->toBe(7)
            ->and($this->task->artifacts()->role('screenshot')->pluck('filename')->all())->toBe(['form.png']);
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

    it('lists shared files with the right fields and never lists walkthrough files', function () {
        $report = putSharedFile($this->task, 'report.html');
        $report->update(['anchor_sequence' => 4, 'shared_with_team' => true]);
        Artifact::create(['yak_task_id' => $this->task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'form.png', 'disk_path' => 'form.png', 'size_bytes' => 1]);
        foreach (['script', 'manifest', 'shot', 'still', 'voiceover', 'cut', 'thumbnail', 'raw'] as $role) {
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
            ->where('sharedFiles.0.url', route('shared-files.show', $report->public_id)));
    });
});

describe('pruning', function () {
    it('keeps shared files when a newer recording replaces the old one', function () {
        $shared = putSharedFile($this->task, 'report.html');
        Storage::disk('artifacts')->put("{$this->task->id}/script.json", 'old');
        Artifact::create(['yak_task_id' => $this->task->id, 'type' => 'file', 'role' => 'script', 'filename' => 'script.json', 'disk_path' => "{$this->task->id}/script.json", 'size_bytes' => 3]);

        queueSandboxFolder($this->sandboxes, ['script.json' => 'new', 'manifest.json' => json_encode(['version' => 3])]);
        app(ThreadArtifacts::class)->collect($this->thread);

        expect(Artifact::find($shared->id))->not->toBeNull()
            ->and(Storage::disk('artifacts')->exists($shared->disk_path))->toBeTrue()
            ->and($this->task->artifacts()->role('script')->count())->toBe(1);
    });

    it('keeps earlier shared files when a later turn shares another', function () {
        queueSandboxFolder($this->sandboxes, ['shared/first.csv' => 'a,b']);
        app(ThreadArtifacts::class)->collect($this->thread);
        queueSandboxFolder($this->sandboxes, ['shared/second.csv' => 'c,d']);
        app(ThreadArtifacts::class)->collect($this->thread);

        expect($this->task->artifacts()->shared()->orderBy('id')->pluck('filename')->all())->toBe(['first.csv', 'second.csv']);
    });
});

describe('versions', function () {
    it('records a version at the event the content changed and keeps the link', function () {
        ThreadEvent::factory()->create(['thread_id' => $this->thread->id, 'sequence' => 3]);
        queueSandboxFolder($this->sandboxes, ['shared/report.html' => '<h1>One</h1>']);
        app(ThreadArtifacts::class)->collect($this->thread);
        $file = $this->task->artifacts()->shared()->sole();

        ThreadEvent::factory()->create(['thread_id' => $this->thread->id, 'sequence' => 9]);
        queueSandboxFolder($this->sandboxes, ['shared/report.html' => '<h1>Two, longer</h1>']);
        app(ThreadArtifacts::class)->collect($this->thread);

        $file->refresh();
        $version = $file->versions()->sole();
        expect($this->task->artifacts()->shared()->count())->toBe(1)
            ->and($file->anchor_sequence)->toBe(3)
            ->and($version->version)->toBe(2)
            ->and($version->anchor_sequence)->toBe(9)
            ->and(Storage::disk('artifacts')->get($file->disk_path))->toBe('<h1>Two, longer</h1>');

        $this->actingAs($this->owner)->get(route('threads.show', $this->thread))->assertInertia(fn (Assert $page) => $page
            ->where('sharedFiles.0.id', $file->public_id)
            ->where('sharedFiles.0.versions.0.version', 2)
            ->where('sharedFiles.0.versions.0.anchorSequence', 9)
            ->where('sharedFiles.0.updatedAt', fn ($at) => $at !== null));
    });

    it('numbers each change and records nothing when a file is saved again unchanged', function () {
        foreach (['a', 'a', 'b', 'b', 'c'] as $content) {
            queueSandboxFolder($this->sandboxes, ['shared/data.csv' => $content]);
            app(ThreadArtifacts::class)->collect($this->thread);
        }

        $file = $this->task->artifacts()->shared()->sole();
        expect($file->versions()->pluck('version')->all())->toBe([2, 3]);
    });

    it('adds a file hash to a file saved before hashes existed without calling it a change', function () {
        $file = putSharedFile($this->task, 'old.csv', 'x');
        queueSandboxFolder($this->sandboxes, ['shared/old.csv' => 'x']);
        app(ThreadArtifacts::class)->collect($this->thread);

        expect($file->refresh()->content_hash)->toBe(md5('x'))->and($file->versions()->count())->toBe(0);
    });

    it('leaves the shared folder in the sandbox and clears the other capture folders', function () {
        queueSandboxFolder($this->sandboxes, ['shared/report.html' => '<h1>One</h1>']);
        app(ThreadArtifacts::class)->collect($this->thread);

        expect(collect($this->sandboxes->calls)->pluck('arguments.command.2')->last())->toContain("find '/workspace/.yak-artifacts' -mindepth 1 -maxdepth 1 ! -name shared");
    });
});

describe('access to files/{publicId}', function () {
    beforeEach(function () {
        $this->file = putSharedFile($this->task, 'report.html', '<h1>Report</h1>');
        $this->stranger = User::factory()->create();
    });

    it('lets a thread reader open the file when it is not shared', function () {
        $this->actingAs($this->owner)->get("/files/{$this->file->public_id}")->assertOk()->assertSee('report.html');
        $this->actingAs($this->owner)->get("/files/{$this->file->public_id}/raw")->assertOk()->assertHeader('Content-Security-Policy', 'sandbox allow-scripts');
    });

    it('runs report scripts in an opaque origin', function () {
        $raw = $this->actingAs($this->owner)->get("/files/{$this->file->public_id}/raw");
        $viewer = $this->actingAs($this->owner)->get("/files/{$this->file->public_id}");

        expect($raw->headers->get('Content-Security-Policy'))->not->toContain('allow-same-origin')
            ->and($viewer->getContent())->toContain('sandbox="allow-scripts"')
            ->and($viewer->getContent())->not->toContain('allow-same-origin');
    });

    it('makes the browser check for a newer version every time it opens the file', function () {
        $header = $this->actingAs($this->owner)->get("/files/{$this->file->public_id}/raw")->assertOk()->headers->get('Cache-Control');

        expect($header)->toContain('no-cache');
    });

    it('lets a person the private thread is shared with open it', function () {
        $reader = User::factory()->create();
        ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $reader->id]);

        $this->actingAs($reader)->get("/files/{$this->file->public_id}")->assertOk();
    });

    it('answers a non-reader like a missing file while it is not shared', function () {
        $hidden = $this->actingAs($this->stranger)->get("/files/{$this->file->public_id}");
        $missing = $this->actingAs($this->stranger)->get('/files/' . str_repeat('0', 26));

        expect($hidden->getStatusCode())->toBe(404)->and($missing->getStatusCode())->toBe(404)
            ->and($hidden->getContent())->toBe($missing->getContent());
        $this->actingAs($this->stranger)->get("/files/{$this->file->public_id}/raw")->assertNotFound();
    });

    it('shows the file alone to any signed-in user once it is shared, with no thread title or link', function () {
        $this->file->update(['shared_with_team' => true]);
        $this->thread->update(['title' => 'Secret layoff plan']);

        $response = $this->actingAs($this->stranger)->get("/files/{$this->file->public_id}")->assertOk();
        $response->assertSee('Shared with the team')->assertDontSee('Secret layoff plan')->assertDontSee("/threads/{$this->thread->public_id}");
        $raw = $this->actingAs($this->stranger)->get("/files/{$this->file->public_id}/raw")->assertOk();
        expect((string) file_get_contents($raw->baseResponse->getFile()->getPathname()))->toBe('<h1>Report</h1>');
    });

    it('shows images inline and downloads other types', function () {
        $image = putSharedFile($this->task, 'chart.png', 'png');
        $csv = putSharedFile($this->task, 'results.csv', 'a,b');
        $this->owner->refresh();

        $this->actingAs($this->owner)->get("/files/{$image->public_id}")->assertOk()->assertHeader('Content-Type', 'image/png');
        expect($this->actingAs($this->owner)->get("/files/{$image->public_id}")->headers->get('Content-Disposition'))->toStartWith('inline');
        expect($this->actingAs($this->owner)->get("/files/{$csv->public_id}")->headers->get('Content-Disposition'))->toStartWith('attachment');
    });

    it('serves videos and PDFs inline so they play in place, and still downloads them on request', function (string $name, string $type) {
        $file = putSharedFile($this->task, $name, 'bytes');
        $this->owner->refresh();

        $shown = $this->actingAs($this->owner)->get("/files/{$file->public_id}")->assertOk()->assertHeader('Content-Type', $type);
        expect($shown->headers->get('Content-Disposition'))->toStartWith('inline')
            ->and($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw")->headers->get('Content-Disposition'))->toStartWith('inline')
            ->and($this->actingAs($this->owner)->get("/files/{$file->public_id}/raw?download=1")->headers->get('Content-Disposition'))->toStartWith('attachment');
    })->with([['demo.mp4', 'video/mp4'], ['demo.webm', 'video/webm'], ['notes.pdf', 'application/pdf']]);

    it('sends a guest to sign in', function () {
        $this->file->update(['shared_with_team' => true]);

        $this->get("/files/{$this->file->public_id}")->assertRedirect();
    });

    it('does not serve a file whose bytes are gone', function () {
        Storage::disk('artifacts')->delete($this->file->disk_path);

        $this->actingAs($this->owner)->get("/files/{$this->file->public_id}")->assertNotFound();
    });

    it('does not serve a walkthrough file through the shared route', function () {
        $shot = Artifact::factory()->screenshot()->create(['yak_task_id' => $this->task->id, 'public_id' => str_repeat('a', 26), 'shared_with_team' => true]);

        $this->actingAs($this->stranger)->get("/files/{$shot->public_id}")->assertNotFound();
    });
});

describe('team share toggle', function () {
    beforeEach(function () {
        $this->file = putSharedFile($this->task, 'report.html');
        $this->url = "/threads/{$this->thread->public_id}/files/{$this->file->public_id}/team-share";
    });

    it('the owner of a private thread can share its files with the team and take it back', function () {
        $this->actingAs($this->owner)->putJson($this->url, ['shared' => true])->assertOk()->assertJson(['sharedWithTeam' => true]);
        expect($this->file->fresh()->shared_with_team)->toBeTrue()->and($this->file->fresh()->shared_at)->not->toBeNull();

        $this->actingAs($this->owner)->putJson($this->url, ['shared' => false])->assertOk();
        expect($this->file->fresh()->shared_with_team)->toBeFalse()->and($this->file->fresh()->shared_at)->toBeNull();
    });

    it('a person a private thread is shared with cannot share its files with the team', function () {
        $reader = User::factory()->create();
        ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $reader->id]);

        $this->actingAs($reader)->putJson($this->url, ['shared' => true])->assertForbidden();
        expect($this->file->fresh()->shared_with_team)->toBeFalse();
    });

    it('hides the thread from a stranger', function () {
        $this->actingAs(User::factory()->create())->putJson($this->url, ['shared' => true])->assertNotFound();
    });

    it('a teammate on a team thread still can share its files with the team', function () {
        $this->thread->update(['visibility' => ThreadVisibility::Team]);

        $this->actingAs(User::factory()->create())->putJson($this->url, ['shared' => true])->assertOk();
        expect($this->file->fresh()->shared_with_team)->toBeTrue();
    });

    it('files of a thread that read a sensitive connection stay with the people who may use it', function () {
        $stranger = User::factory()->create();
        $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
        $connection->users()->attach($this->owner->id);
        ThreadConnectionUse::factory()->create(['root_thread_id' => $this->thread->id, 'connection_id' => $connection->id, 'first_used_by_user_id' => $this->owner->id]);
        $this->file->update(['shared_with_team' => true]);

        $this->actingAs($this->owner)->putJson($this->url, ['shared' => true])->assertStatus(422);
        $this->actingAs($stranger)->get("/files/{$this->file->public_id}")->assertNotFound();
        $this->actingAs($this->owner)->get("/files/{$this->file->public_id}")->assertOk();

        $connection->update(['access' => ConnectionAccess::Everyone]);
        $this->actingAs($stranger)->get("/files/{$this->file->public_id}")->assertOk();
    });

    it('404s a file that is not on the thread', function () {
        $other = putSharedFile(YakTask::factory()->create(), 'other.html');

        $this->actingAs($this->owner)->putJson("/threads/{$this->thread->public_id}/files/{$other->public_id}/team-share", ['shared' => true])->assertNotFound();
    });
});

it('tells Claude where to save shared files', function () {
    $prompt = YakPromptBuilder::threadSystemPrompt($this->task, $this->thread);

    expect($prompt)->toContain('SHARED FILES')->toContain('.yak-artifacts/shared/')->toContain('Do not mention the folder path')->toContain('900px')->toContain('no localStorage')->toContain('image syntax only for image files');
});

/** A finished run on the thread that $requester asked for, with the turn event the page lists it by. */
function sharedFileRun(Thread $thread, YakTask $task, int $sequence, User $requester): TaskRun
{
    $run = TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => 'completed', 'started_at' => now()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $requester->id, 'author_name' => $requester->name]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);

    return $run;
}

describe('who asked for a version', function () {
    it('stores the run that produced a shared file version', function () {
        $run = TaskRun::factory()->create(['yak_task_id' => $this->task->id, 'thread_id' => $this->thread->id]);
        queueSandboxFolder($this->sandboxes, ['shared/report.html' => '<h1>One</h1>']);
        app(ThreadArtifacts::class)->collect($this->thread, $run);
        queueSandboxFolder($this->sandboxes, ['shared/report.html' => '<h1>Two, longer</h1>']);
        app(ThreadArtifacts::class)->collect($this->thread, $run);

        $file = $this->task->artifacts()->shared()->sole();
        expect($file->task_run_id)->toBe($run->id)
            ->and($file->versions()->sole()->task_run_id)->toBe($run->id);
    });

    it('stores no run when none is given', function () {
        queueSandboxFolder($this->sandboxes, ['shared/report.html' => '<h1>One</h1>']);
        app(ThreadArtifacts::class)->collect($this->thread);

        expect($this->task->artifacts()->shared()->sole()->task_run_id)->toBeNull();
    });

    it('says who asked for each version in a shared thread', function () {
        $this->thread->update(['shared_work_started_at' => now()->subHour()]);
        [$jonas, $priya] = [User::factory()->create(['name' => 'Jonas Lund']), User::factory()->create(['name' => 'Priya Nair'])];
        $first = sharedFileRun($this->thread, $this->task, 1, $jonas);
        $second = sharedFileRun($this->thread, $this->task, 2, $priya);
        ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $second->id, 'author_user_id' => $jonas->id, 'author_name' => 'Jonas Lund', 'text' => 'Bigger']);
        $file = putSharedFile($this->task, 'report.html');
        $file->update(['task_run_id' => $first->id]);
        $file->versions()->create(['version' => 2, 'content_hash' => 'a', 'task_run_id' => $second->id]);

        $this->actingAs($this->owner)->get(route('threads.show', $this->thread))->assertInertia(fn (Assert $page) => $page
            ->where('sharedFiles.0.versions.0.askedBy.0.name', 'Priya Nair')
            ->where('sharedFiles.0.versions.0.askedBy.1.name', 'Jonas Lund')
            ->has('sharedFiles.0.versions.0.askedBy', 2)
            ->where('sharedFiles.0.askedBy.0.name', 'Priya Nair')
            ->where('sharedFiles.0.firstAskedBy.0.name', 'Jonas Lund'));
    });

    it('says who asked for a file that has no later version', function () {
        $this->thread->update(['shared_work_started_at' => now()->subHour()]);
        $run = sharedFileRun($this->thread, $this->task, 1, User::factory()->create(['name' => 'Jonas Lund']));
        putSharedFile($this->task, 'report.html')->update(['task_run_id' => $run->id]);

        $this->actingAs($this->owner)->get(route('threads.show', $this->thread))->assertInertia(fn (Assert $page) => $page
            ->where('sharedFiles.0.askedBy.0.name', 'Jonas Lund'));
    });

    it('says nobody asked in a thread with one person', function () {
        $run = sharedFileRun($this->thread, $this->task, 1, User::factory()->create());
        $file = putSharedFile($this->task, 'report.html');
        $file->update(['task_run_id' => $run->id]);
        $file->versions()->create(['version' => 2, 'content_hash' => 'a', 'task_run_id' => $run->id]);

        $this->actingAs($this->owner)->get(route('threads.show', $this->thread))->assertInertia(fn (Assert $page) => $page
            ->where('sharedFiles.0.askedBy', [])
            ->where('sharedFiles.0.versions.0.askedBy', []));
    });

    it('says nobody asked for a version saved before runs were recorded', function () {
        $this->thread->update(['shared_work_started_at' => now()->subHour()]);
        $file = putSharedFile($this->task, 'report.html');
        $file->versions()->create(['version' => 2, 'content_hash' => 'a']);

        $this->actingAs($this->owner)->get(route('threads.show', $this->thread))->assertInertia(fn (Assert $page) => $page
            ->where('sharedFiles.0.askedBy', [])
            ->where('sharedFiles.0.versions.0.askedBy', []));
    });

    it('builds asked-by people for many versions with a fixed number of queries', function () {
        $this->thread->update(['shared_work_started_at' => now()->subHour()]);
        $file = putSharedFile($this->task, 'report.html');
        $addVersions = function (int $from, int $to) use ($file): void {
            foreach (range($from, $to) as $number) {
                $run = sharedFileRun($this->thread, $this->task, $number, User::factory()->create());
                $file->versions()->create(['version' => $number, 'content_hash' => "h{$number}", 'task_run_id' => $run->id]);
            }
        };
        $countQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            ThreadSharedFilesData::for($this->thread->fresh());
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $addVersions(2, 4);
        $withThree = $countQueries();
        $addVersions(5, 31);
        $withThirty = $countQueries();

        expect($file->versions()->count())->toBe(30)->and($withThirty)->toBe($withThree);
    });
});
