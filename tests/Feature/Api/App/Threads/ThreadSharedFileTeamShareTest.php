<?php

use App\Enums\ThreadShareMode;
use App\Models\Artifact;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadSharing;
use Tests\Support\ContractFixture;

function teamSharePath(Thread $thread, Artifact $file): string
{
    return appThreadPath($thread, "/files/{$file->public_id}/team-share");
}

/** @return array{0: Thread, 1: User, 2: Artifact, 3: array<string, string>} */
function threadWithSharedFile(): array
{
    $owner = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($owner);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $file = Artifact::factory()->shared('report.html')->create(['yak_task_id' => $task->id]);

    return [$thread, $owner, $file, phoneHeadersFor($owner)];
}

it('turns team sharing of a shared file on and off, answering with the id the thread show carries', function () {
    [$thread, , $file, $headers] = threadWithSharedFile();

    $on = $this->putJson(teamSharePath($thread, $file), ['shared' => true], $headers)->assertOk()
        ->assertExactJson(['id' => $file->public_id, 'sharedWithTeam' => true]);
    expect($file->fresh()->shared_with_team)->toBeTrue()->and($file->fresh()->shared_at)->not->toBeNull();
    ContractFixture::assertMatches('app', 'thread-file-team-share', $on->json(), ['id']);

    expect($this->getJson(appThreadPath($thread), $headers)->json('sharedFiles.0.id'))->toBe($file->public_id);

    $this->putJson(teamSharePath($thread, $file), ['shared' => false], $headers)->assertOk()->assertExactJson(['id' => $file->public_id, 'sharedWithTeam' => false]);
    expect($file->fresh()->shared_at)->toBeNull();
});

it('answers 404 for a hidden thread and for a file of another thread', function () {
    [$thread, , $file, $headers] = threadWithSharedFile();
    $stranger = phoneHeadersFor(User::factory()->create());
    [, , $otherFile] = threadWithSharedFile();

    $stranger = $this->putJson(teamSharePath($thread, $file), ['shared' => true], $stranger)->assertNotFound();
    $other = $this->putJson(teamSharePath($thread, $otherFile), ['shared' => true], $headers)->assertNotFound();
    $missing = $this->putJson(appThreadPath($thread, '/files/0000000000000000000000000z/team-share'), ['shared' => true], $headers)->assertNotFound();

    expect($stranger->json('error'))->toBe('not_found')->and($other->json())->toBe($stranger->json())->and($missing->json())->toBe($stranger->json());
    expect($file->fresh()->shared_with_team)->toBeFalse();
});

it('answers 403 to a share recipient and changes nothing', function () {
    [$thread, $owner, $file] = threadWithSharedFile();
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);

    $this->putJson(teamSharePath($thread, $file), ['shared' => true], phoneHeadersFor($recipient))->assertForbidden()->assertJsonPath('error', 'forbidden');
    expect($file->fresh()->shared_with_team)->toBeFalse();
});

it('rejects a body without a boolean', function (mixed $body) {
    [$thread, , $file, $headers] = threadWithSharedFile();

    $this->putJson(teamSharePath($thread, $file), $body, $headers)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['shared']]]);
})->with([[[]], [['shared' => 'maybe']]]);

it('refuses without a token and with a computer token, and throttles in the composer bucket', function () {
    [$thread, $owner, $file, $headers] = threadWithSharedFile();

    $this->putJson(teamSharePath($thread, $file), ['shared' => true], ['X-Yak-Protocol' => '1'])->assertUnauthorized();
    [, $computerHeaders] = phoneWithHeaders(['user_id' => $owner->id], isPhone: false);
    $this->putJson(teamSharePath($thread, $file), ['shared' => true], $computerHeaders)->assertUnauthorized();

    foreach (range(1, 30) as $ignored) {
        $this->putJson(teamSharePath($thread, $file), ['shared' => true], $headers)->assertOk();
    }

    $this->putJson(teamSharePath($thread, $file), ['shared' => true], $headers)->assertTooManyRequests();
});
