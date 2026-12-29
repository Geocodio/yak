<?php

use App\Enums\ThreadAccessRequestStatus;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Mail\ThreadAccessGivenMail;
use App\Mail\ThreadAccessRequestedMail;
use App\Models\Thread;
use App\Models\ThreadAccessRequest;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadSecretFiles;
use App\Services\Threads\ThreadSharing;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Mail::fake();
    $this->owner = User::factory()->create(['name' => 'Dana Reyes', 'email' => 'dana@example.com']);
    $this->person = User::factory()->create(['name' => 'Sam Okafor', 'email' => 'sam@example.com']);
    $this->thread = Thread::factory()->private($this->owner)->create(['title' => 'Quarterly pricing notes', 'repo' => 'secret/repo']);
});

test('a signed-in person sees that a private thread exists and who owns it, and nothing else', function () {
    $response = $this->actingAs($this->person)->get(route('threads.show', $this->thread))->assertForbidden();

    $response->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Unavailable')
        ->where('state', 'private')
        ->where('threadId', $this->thread->public_id)
        ->where('owner', ['name' => 'Dana Reyes', 'firstName' => 'Dana'])
        ->where('request', 'none')
        ->where('auth.user.email', 'sam@example.com')
        ->missing('thread'));

    expect($response->getContent())->not->toContain('Quarterly pricing notes')
        ->not->toContain('secret/repo')
        ->not->toContain('dana@example.com');
});

test('a guest is sent to sign in and learns nothing', function () {
    $this->get(route('threads.show', $this->thread))->assertRedirect(route('login'));
    $this->post(route('threads.access-requests.store', $this->thread->public_id))->assertRedirect(route('login'));
});

test('a link that leads nowhere gets the not-found page', function (string $path) {
    $this->actingAs($this->person)->get($path)->assertNotFound()->assertInertia(fn (Assert $page) => $page
        ->component('Threads/Unavailable')
        ->where('state', 'missing')
        ->where('owner', null));
})->with(['unknown id' => '/threads/zzzzzzzz', 'cut-off id' => '/threads/abc', 'old task link' => '/tasks/zzzzzzzz']);

test('a guessed numeric id never confirms a private thread, and JSON keeps its plain 404', function () {
    $this->actingAs($this->person);

    $this->get("/threads/{$this->thread->id}")->assertNotFound()->assertInertia(fn (Assert $page) => $page->where('state', 'missing'));
    $this->getJson(route('threads.show', $this->thread))->assertNotFound()->assertJsonMissingPath('owner');
    $this->post(route('threads.access-requests.store', $this->thread->id))->assertNotFound();
});

test('asking records one request and emails the owner once, with the title', function () {
    $this->actingAs($this->person);
    $this->post(route('threads.access-requests.store', $this->thread->public_id))->assertRedirect(route('threads.show', $this->thread));
    $this->post(route('threads.access-requests.store', $this->thread->public_id));

    expect(ThreadAccessRequest::sole())->thread_id->toBe($this->thread->id)->user_id->toBe($this->person->id)->status->toBe(ThreadAccessRequestStatus::Pending);
    $this->get(route('threads.show', $this->thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page->where('request', 'pending'));

    Mail::assertQueuedCount(1);
    Mail::assertQueued(ThreadAccessRequestedMail::class, function (ThreadAccessRequestedMail $mail) {
        $mail->assertHasSubject('Sam Okafor asks for access to your thread');
        $mail->assertSeeInHtml(route('threads.show', $this->thread));
        $mail->assertSeeInText('Sam Okafor (sam@example.com) opened a link');
        $mail->assertSeeInHtml('Quarterly pricing notes');
        $mail->assertSeeInText('Quarterly pricing notes');

        return $mail->hasTo('dana@example.com');
    });
});

test('the access emails leave out the title of a thread that read a sensitive connection', function () {
    readsSensitiveConnection($this->thread);

    foreach ([new ThreadAccessRequestedMail($this->person, $this->thread), new ThreadAccessGivenMail($this->owner, $this->thread)] as $mail) {
        $mail->assertDontSeeInHtml('Quarterly pricing notes');
        $mail->assertDontSeeInText('Quarterly pricing notes');
        $mail->assertSeeInText('private thread');
    }
});

test('asking from a sub-thread is a request for the whole stack', function () {
    $child = Thread::factory()->create(['root_thread_id' => $this->thread->id, 'parent_thread_id' => $this->thread->id]);

    $this->actingAs($this->person)->post(route('threads.access-requests.store', $child->public_id));

    expect(ThreadAccessRequest::sole()->thread_id)->toBe($this->thread->id);
    $this->get(route('threads.show', $child))->assertForbidden()->assertInertia(fn (Assert $page) => $page->where('request', 'pending'));
});

test('someone who can already see the thread makes no request', function () {
    $team = Thread::factory()->create();

    $this->actingAs($this->owner)->post(route('threads.access-requests.store', $this->thread->public_id));
    $this->actingAs($this->person)->post(route('threads.access-requests.store', $team->public_id));

    expect(ThreadAccessRequest::count())->toBe(0);
    Mail::assertNothingOutgoing();
});

test('a private thread without an owner takes no request', function () {
    $this->thread->forceFill(['owner_user_id' => null])->save();

    $this->actingAs($this->person)->post(route('threads.access-requests.store', $this->thread->public_id));

    expect(ThreadAccessRequest::count())->toBe(0);
    $this->get(route('threads.show', $this->thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page->where('owner', null));
});

test('the owner sees the request on the thread and in Needs you', function () {
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);
    $this->mock(ThreadSecretFiles::class)->shouldReceive('for')->andReturn(['files' => ['.env.local'], 'memoryFolder' => null, 'memoryFiles' => []]);

    $this->actingAs($this->owner)->get(route('threads.show', $this->thread))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('accessRequests.requests.0.id', $request->id)
        ->where('accessRequests.requests.0.person.name', 'Sam Okafor')
        ->where('accessRequests.secretFiles', ['.env.local']));

    $row = ThreadList::for($this->owner)['needsYou'][0];
    expect($row['needsYouReason'])->toBe('access_request')->and($row['needsYouLabel'])->toBe('Sam Okafor asks for access');
});

test('a person the thread is shared with sees no requests and cannot decide', function () {
    $guest = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $guest->id]);
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);

    $this->actingAs($guest);
    $this->get(route('threads.show', $this->thread))->assertOk()->assertInertia(fn (Assert $page) => $page->where('accessRequests', null));
    $this->post(route('threads.access-requests.approve', [$this->thread, $request]))->assertForbidden();
    $this->post(route('threads.access-requests.decline', [$this->thread, $request]))->assertForbidden();

    expect($request->fresh()->status)->toBe(ThreadAccessRequestStatus::Pending)
        ->and(ThreadList::for($guest)['needsYou'])->toBe([]);
});

test('the person who asks cannot approve their own request', function () {
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);
    $ownThread = Thread::factory()->private($this->person)->create();

    $this->actingAs($this->person);
    $this->post(route('threads.access-requests.approve', [$this->thread, $request]))->assertNotFound();
    $this->post(route('threads.access-requests.approve', [$ownThread, $request]))->assertNotFound();

    expect(ThreadShare::count())->toBe(0);
});

test('approving shares the thread with that person, keeps the others and emails them', function () {
    $guest = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $guest->id]);
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);

    $this->actingAs($this->owner);
    $this->post(route('threads.access-requests.approve', [$this->thread, $request]))->assertRedirect();
    $this->post(route('threads.access-requests.approve', [$this->thread, $request]))->assertRedirect();

    expect(ThreadShare::where('thread_id', $this->thread->id)->pluck('user_id')->all())->toEqualCanonicalizing([$guest->id, $this->person->id])
        ->and($this->thread->fresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and($request->fresh()->status)->toBe(ThreadAccessRequestStatus::Approved);

    Mail::assertQueuedCount(1);
    Mail::assertQueued(ThreadAccessGivenMail::class, function (ThreadAccessGivenMail $mail) {
        $mail->assertHasSubject('Dana Reyes gave you access to a thread');
        $mail->assertSeeInHtml(route('threads.show', $this->thread));
        $mail->assertSeeInHtml('Quarterly pricing notes');
        $mail->assertSeeInText('Quarterly pricing notes');

        return $mail->hasTo('sam@example.com');
    });

    $this->actingAs($this->person)->get(route('threads.show', $this->thread))->assertOk();
});

test('sharing from the dialog answers the open request too', function () {
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);

    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::Everyone);

    expect($request->fresh()->status)->toBe(ThreadAccessRequestStatus::Approved);
    Mail::assertQueued(ThreadAccessGivenMail::class, 1);
});

test('a declined person can ask again after a day', function () {
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);
    $this->actingAs($this->owner)->post(route('threads.access-requests.decline', [$this->thread, $request]))->assertRedirect();

    $this->actingAs($this->person);
    $this->post(route('threads.access-requests.store', $this->thread->public_id));
    $this->get(route('threads.show', $this->thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page->where('request', 'declined'));
    Mail::assertNothingOutgoing();

    $this->travel(25)->hours();
    $this->get(route('threads.show', $this->thread))->assertInertia(fn (Assert $page) => $page->where('request', 'none'));
    $this->post(route('threads.access-requests.store', $this->thread->public_id));

    expect($request->fresh()->status)->toBe(ThreadAccessRequestStatus::Pending);
    Mail::assertQueued(ThreadAccessRequestedMail::class, 1);
});

test('a person whose access was removed can ask again', function () {
    ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id, 'status' => ThreadAccessRequestStatus::Approved, 'decided_at' => now()]);

    $this->actingAs($this->person)->post(route('threads.access-requests.store', $this->thread->public_id));

    expect(ThreadAccessRequest::sole()->status)->toBe(ThreadAccessRequestStatus::Pending);
});

test('an open request changes the key that refreshes open thread pages', function () {
    $before = ThreadShowChanged::key($this->thread->id);
    ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);

    expect(ThreadShowChanged::key($this->thread->id))->not->toBe($before);
});

test('a page that stays open gets the state of the request alone', function () {
    $this->actingAs($this->person)->postJson(route('threads.access-requests.store', $this->thread->public_id))
        ->assertOk()
        ->assertExactJson(['request' => 'pending']);
});
