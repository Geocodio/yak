<?php

use App\Models\Artifact;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

function viewerArtifact(string $state = 'screenshot'): Artifact
{
    Storage::fake('artifacts');
    $artifact = Artifact::factory()->{$state}()->create(['yak_task_id' => YakTask::factory()->create()->id]);
    Storage::disk('artifacts')->put($artifact->disk_path, '0123456789');

    return $artifact;
}

it('serves a signed link without a login and keeps the link the same for the whole hour', function () {
    $this->travelTo('2026-12-12 11:05:00');
    $artifact = viewerArtifact();
    $url = $artifact->signedUrl();
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    parse_str((string) parse_url($artifact->signedUrl(1), PHP_URL_QUERY), $short);

    expect(parse_url($url, PHP_URL_PATH))->toBe("/artifacts/{$artifact->task->public_id}/{$artifact->filename}")
        ->and((int) $query['expires'])->toBe(now()->setTime(12, 0)->addDays(7)->getTimestamp())
        ->and((int) $short['expires'])->toBe(now()->setTime(12, 0)->addDay()->getTimestamp());

    $this->travelTo('2026-12-12 11:47:30');
    expect($artifact->signedUrl())->toBe($url);

    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('refuses a guest without a valid signature', function () {
    $artifact = viewerArtifact();
    $route = ['task' => $artifact->task->public_id, 'filename' => $artifact->filename];

    $this->get(route('artifacts.show', $route))->assertForbidden();
    $this->get(str_replace('signature=', 'signature=tampered', $artifact->signedUrl()))->assertForbidden();
    $this->get(URL::temporarySignedRoute('artifacts.show', now()->subSecond(), $route))->assertForbidden();
});

it('serves a signed-in person and answers 404 or 416 when there is nothing to send', function () {
    $artifact = viewerArtifact();
    $url = route('artifacts.show', ['task' => $artifact->task->public_id, 'filename' => $artifact->filename]);
    $this->actingAs(User::factory()->create());

    $this->get($url)->assertOk();
    $this->get($url, ['Range' => 'bytes=9-'])->assertStatus(206);
    $this->get($url, ['Range' => 'bytes=10-'])->assertStatus(416)->assertHeader('Content-Range', 'bytes */10');
    $this->get($url, ['Range' => 'bytes=12-11'])->assertOk();
    $this->get($url . '.missing')->assertNotFound();

    Storage::disk('artifacts')->delete($artifact->disk_path);
    $this->get($url)->assertNotFound();
});

it('shows a research report in a frame with a link back, to signed-in people only', function () {
    $artifact = viewerArtifact('research');
    $task = $artifact->task;
    $url = route('artifacts.viewer', ['task' => $task->public_id, 'filename' => $artifact->filename]);

    $this->get($url)->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create());
    $this->get($url)->assertOk()
        ->assertSee('Back to Task #' . $task->id)
        ->assertSee($artifact->filename)
        ->assertSee('artifact-iframe', false)
        ->assertSee('back-to-task', false)
        ->assertSee(route('threads.show', $task->thread()->first()));
    $this->get($url . '.missing')->assertNotFound();
});
