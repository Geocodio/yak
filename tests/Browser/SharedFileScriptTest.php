<?php

use App\Enums\ThreadSandboxState;
use App\Enums\ThreadVisibility;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\ThreadArtifacts;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * A shared file made by a real collection from the deal board fixture. A small script right after the charset
 * collects every message the window receives into `window.__got`; it runs before the page's DOMContentLoaded, so
 * the frame script's first message is caught too. `$extraHead` is added after it.
 *
 * @return array{0: User, 1: Artifact}
 */
function scriptedSharedFile(string $extraHead = ''): array
{
    Storage::fake('artifacts');
    $sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $sandboxes);

    $user = User::factory()->create();
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $user->id]);
    YakTask::factory()->create(['thread_id' => $thread->id]);

    $collector = '<script>window.__got = []; window.addEventListener("message", function (event) { window.__got.push(event.data); });</script>' . $extraHead;
    $html = str_replace('<meta charset="utf-8">', '<meta charset="utf-8">' . $collector, (string) file_get_contents(base_path('tests/Fixtures/shared-files/deal-board.html')));

    $sandboxes->queueExecResult(Process::result(strlen($html) . "\n/tmp/yak-pull.test"));
    $sandboxes->queueExecResult(Process::result(base64_encode($html)));
    app(ThreadArtifacts::class)->collectShared($thread, ['board.html']);

    return [$user, Artifact::query()->shared()->sole()];
}

it('cannot read the parent page or Yak\'s cookies', function () {
    // The file reports what it can reach to the page that frames it, again and again: the page may start listening after the frame ran.
    $probe = '<script>(function () { var result = {}; try { void window.parent.document.title; result.parent = "read"; } catch (error) { result.parent = error.name; } try { void document.cookie; result.cookie = "read"; } catch (error) { result.cookie = error.name; } setInterval(function () { window.parent.postMessage({ probe: result }, "*"); }, 100); }());</script>';
    [$user, $file] = scriptedSharedFile($probe);
    $this->actingAs($user);

    $page = visit(route('shared-files.show', ['publicId' => $file->public_id]));
    $page->script('window.addEventListener("message", function (event) { if (event.data && event.data.probe) { document.documentElement.dataset.probe = JSON.stringify(event.data.probe); } }); true');

    $page->assertScript('document.documentElement.dataset.probe', '{"parent":"SecurityError","cookie":"SecurityError"}')
        ->assertScript('document.querySelector("iframe").getAttribute("sandbox")', 'allow-scripts');
    $page->assertScript('(function () { try { void frames[0].document.cookie; return "read"; } catch (error) { return error.name; } })()', 'SecurityError');
});
