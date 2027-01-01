<?php

use App\Enums\ThreadShareMode;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadSharing;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\ContractFixture;

/** @return array{0: Thread, 1: User, 2: User} */
function appShareThread(): array
{
    $owner = User::factory()->create(['name' => 'Test person']);
    $other = User::factory()->create(['name' => 'Second person']);

    return [privateThreadOf($owner, ['title' => 'Retry failed uploads', 'repo' => 'example/api']), $owner, $other];
}

/** @return array{0: Thread, 1: User, 2: Artifact, 3: array<string, string>} */
function appThreadWithTeamFile(array $thread = []): array
{
    $owner = User::factory()->create(['name' => 'Test person']);
    $thread = privateThreadOf($owner, $thread);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    $file = Artifact::factory()->shared('report.html')->create(['yak_task_id' => $task->id]);

    return [$thread, $owner, $file, phoneHeadersFor($owner)];
}

function appTeamSharePath(Thread $thread, Artifact $file): string
{
    return appThreadPath($thread, "/files/{$file->public_id}/team-share");
}

it('shows the sharing of a private thread to its owner', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $owner] = appShareThread();

    $response = $this->getJson(appThreadPath($thread, '/share'), phoneHeadersFor($owner))->assertOk()
        ->assertJsonPath('mode', 'only_me');

    expect(collect($response->json('people'))->pluck('name')->all())->toBe(['Second person', 'Test person'])
        ->and($response->json('userIds'))->toBe([]);
    ContractFixture::assertMatches('app', 'thread-share', $response->json(), ['people.*.id', 'userIds.*']);
});

it('shares with chosen people', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-15 12:00:00'));
    [$thread, $owner, $other] = appShareThread();
    $theirs = phoneHeadersFor($other);
    $this->getJson(appThreadPath($thread), $theirs)->assertNotFound();

    $response = $this->putJson(appThreadPath($thread, '/share'), ['mode' => 'people', 'user_ids' => [$other->id]], phoneHeadersFor($owner))
        ->assertOk()->assertExactJson(['mode' => 'people', 'userIds' => [$other->id]]);

    $this->getJson(appThreadPath($thread), $theirs)->assertOk();
    ContractFixture::assertMatches('app', 'thread-share-updated', $response->json(), ['userIds.*']);
});

it('refuses a share that is not valid and names the field', function () {
    [$thread, $owner] = appShareThread();
    $headers = phoneHeadersFor($owner);

    foreach ([[['mode' => 'everyone_on_earth'], 'mode'], [['mode' => 'people'], 'user_ids'], [['mode' => 'people', 'user_ids' => range(1, 201)], 'user_ids']] as [$body, $field]) {
        $response = $this->putJson(appThreadPath($thread, '/share'), $body, $headers)->assertUnprocessable()->assertJsonPath('error', 'validation_failed');

        expect(array_keys($response->json('details.errors')))->toBe([$field]);
    }
});

it('refuses a person who is not the owner', function () {
    [$thread, $owner, $recipient] = appShareThread();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);
    $team = Thread::factory()->create(['owner_user_id' => $owner->id]);
    $headers = phoneHeadersFor($recipient);

    foreach ([$thread, $team] as $theirs) {
        $this->getJson(appThreadPath($theirs, '/share'), $headers)->assertForbidden()->assertJsonPath('error', 'forbidden');
        $this->putJson(appThreadPath($theirs, '/share'), ['mode' => 'only_me'], $headers)->assertForbidden()->assertJsonPath('error', 'forbidden');
    }

    expect(ThreadShare::where('thread_id', $thread->id)->count())->toBe(1)
        ->and($team->fresh()->isPrivate())->toBeFalse();
});

it('asks to try again when the thread lock cannot be taken in time', function () {
    [$thread, $owner] = appShareThread();
    Thread::updating(fn () => throw tap(new QueryException('mysql', 'select 1', [], new PDOException('Lock wait timeout exceeded')), fn ($exception) => $exception->errorInfo = [null, 1205, 'Lock wait timeout exceeded']));

    $this->putJson(appThreadPath($thread, '/share'), ['mode' => 'everyone'], phoneHeadersFor($owner))
        ->assertStatus(503)
        ->assertExactJson(['error' => 'unavailable', 'message' => 'Yak is busy changing this thread. Try again in a few seconds.']);
});

it('turns team sharing of a shared file on and off, answering with the id the thread show carries', function () {
    [$thread, , $file, $headers] = appThreadWithTeamFile();

    $on = $this->putJson(appTeamSharePath($thread, $file), ['shared' => true], $headers)->assertOk()
        ->assertExactJson(['id' => $file->public_id, 'sharedWithTeam' => true]);
    expect($file->fresh()->shared_with_team)->toBeTrue()->and($file->fresh()->shared_at)->not->toBeNull();
    ContractFixture::assertMatches('app', 'thread-file-team-share', $on->json(), ['id']);

    expect($this->getJson(appThreadPath($thread), $headers)->json('sharedFiles.0.id'))->toBe($file->public_id);

    $this->putJson(appTeamSharePath($thread, $file), ['shared' => false], $headers)->assertOk()->assertExactJson(['id' => $file->public_id, 'sharedWithTeam' => false]);
    expect($file->fresh()->shared_at)->toBeNull();
});

it('answers 404 for a hidden thread and for a file of another thread', function () {
    [$thread, , $file, $headers] = appThreadWithTeamFile();
    [, , $otherFile] = appThreadWithTeamFile();

    $hidden = $this->putJson(appTeamSharePath($thread, $file), ['shared' => true], phoneHeadersFor(User::factory()->create()))->assertNotFound()->assertJsonPath('error', 'not_found');
    $other = $this->putJson(appTeamSharePath($thread, $otherFile), ['shared' => true], $headers)->assertNotFound();
    $missing = $this->putJson(appThreadPath($thread, '/files/0000000000000000000000000z/team-share'), ['shared' => true], $headers)->assertNotFound();

    expect($other->json())->toBe($hidden->json())->and($missing->json())->toBe($hidden->json())
        ->and($file->fresh()->shared_with_team)->toBeFalse()
        ->and($otherFile->fresh()->shared_with_team)->toBeFalse();
});

it('leaves a file of a private thread to its owner, and a file of a team thread to every teammate', function () {
    [$thread, $owner, $file] = appThreadWithTeamFile();
    $recipient = User::factory()->create();
    app(ThreadSharing::class)->apply($thread, $owner, ThreadShareMode::People, [$recipient->id]);
    [$team, , $teamFile] = appThreadWithTeamFile(['visibility' => 'team']);
    $headers = phoneHeadersFor($recipient);

    $this->putJson(appTeamSharePath($thread, $file), ['shared' => true], $headers)->assertForbidden()->assertJsonPath('error', 'forbidden');
    $this->putJson(appTeamSharePath($team, $teamFile), ['shared' => true], $headers)->assertOk();

    expect($file->fresh()->shared_with_team)->toBeFalse()
        ->and($teamFile->fresh()->shared_with_team)->toBeTrue();
});

it('refuses a file share without a boolean and stops the 31st request of a minute', function () {
    [$thread, $owner, $file] = appThreadWithTeamFile();
    [$device, $headers] = phoneWithHeaders(['user_id' => $owner->id]);

    foreach ([[], ['shared' => 'maybe']] as $body) {
        $this->putJson(appTeamSharePath($thread, $file), $body, $headers)->assertStatus(422)->assertJsonStructure(['details' => ['errors' => ['shared']]]);
    }

    foreach (range(1, 27) as $ignored) {
        RateLimiter::hit(md5('app-composer' . 'composer:' . $device->id));
    }

    $this->putJson(appTeamSharePath($thread, $file), ['shared' => true], $headers)->assertOk();
    $this->putJson(appTeamSharePath($thread, $file), ['shared' => true], $headers)->assertTooManyRequests();
});

it('shares a thread that read sensitive data only with people who may use the connection', function () {
    [$thread, $owner, $file, $headers] = appThreadWithTeamFile();
    $other = User::factory()->create();
    $connection = Connection::factory()->sensitive()->create(['access' => 'chosen']);
    $connection->users()->attach($owner->id);
    ThreadConnectionUse::query()->create(['root_thread_id' => $thread->id, 'connection_id' => $connection->id]);

    foreach ([['mode' => 'everyone'], ['mode' => 'people', 'user_ids' => [$other->id]]] as $body) {
        $this->putJson(appThreadPath($thread, '/share'), $body, $headers)->assertStatus(422)->assertJsonPath('error', 'sensitive_connection');
    }

    $this->putJson(appTeamSharePath($thread, $file), ['shared' => true], $headers)->assertStatus(422)->assertJsonPath('error', 'sensitive_connection');

    expect(ThreadShare::count())->toBe(0)
        ->and($thread->fresh()->isPrivate())->toBeTrue()
        ->and($file->fresh()->shared_with_team)->toBeFalse();

    $connection->users()->attach($other->id);
    $this->putJson(appThreadPath($thread, '/share'), ['mode' => 'people', 'user_ids' => [$other->id]], $headers)->assertOk();
});
