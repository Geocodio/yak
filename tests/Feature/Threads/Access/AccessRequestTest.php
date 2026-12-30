<?php

use App\Enums\ThreadAccessRequestStatus;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Mail\ThreadAccessGivenMail;
use App\Mail\ThreadAccessRequestedMail;
use App\Models\Repository;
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

it('tells a signed-in person that a private thread exists and who owns it, and nothing else', function () {
    $this->get(route('threads.show', $this->thread))->assertRedirect(route('login'));
    $this->post(route('threads.access-requests.store', $this->thread->public_id))->assertRedirect(route('login'));

    $response = $this->actingAs($this->person)->get(route('threads.show', $this->thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page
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

    foreach (['/threads/zzzzzzzz', '/threads/abc', '/tasks/zzzzzzzz', "/threads/{$this->thread->id}"] as $path) {
        $this->get($path)->assertNotFound()->assertInertia(fn (Assert $page) => $page
            ->component('Threads/Unavailable')
            ->where('state', 'missing')
            ->where('owner', null));
    }

    $this->getJson(route('threads.show', $this->thread))->assertNotFound()->assertJsonMissingPath('owner');
    $this->post(route('threads.access-requests.store', $this->thread->id))->assertNotFound();
});

it('records one request for the whole stack and emails the owner once', function () {
    $child = Thread::factory()->create(['root_thread_id' => $this->thread->id, 'parent_thread_id' => $this->thread->id]);
    $key = ThreadShowChanged::key($this->thread->id);
    $this->actingAs($this->person);

    $this->postJson(route('threads.access-requests.store', $child->public_id))->assertOk()->assertExactJson(['request' => 'pending']);
    $this->post(route('threads.access-requests.store', $this->thread->public_id))->assertRedirect(route('threads.show', $this->thread));

    expect(ThreadAccessRequest::sole())->thread_id->toBe($this->thread->id)->user_id->toBe($this->person->id)->status->toBe(ThreadAccessRequestStatus::Pending)
        ->and(ThreadShowChanged::key($this->thread->id))->not->toBe($key);
    $this->get(route('threads.show', $child))->assertForbidden()->assertInertia(fn (Assert $page) => $page->where('request', 'pending'));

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

it('leaves the title of a thread that read a sensitive connection out of the access emails', function () {
    readsSensitiveConnection($this->thread);

    foreach ([new ThreadAccessRequestedMail($this->person, $this->thread), new ThreadAccessGivenMail($this->owner, $this->thread)] as $mail) {
        $mail->assertDontSeeInHtml('Quarterly pricing notes');
        $mail->assertDontSeeInText('Quarterly pricing notes');
        $mail->assertSeeInText('private thread');
    }
});

it('takes no request from who can see the thread, or for a thread without an owner', function () {
    $team = Thread::factory()->create();
    $this->actingAs($this->owner)->post(route('threads.access-requests.store', $this->thread->public_id));
    $this->actingAs($this->person)->post(route('threads.access-requests.store', $team->public_id));

    $this->thread->forceFill(['owner_user_id' => null])->save();
    $this->post(route('threads.access-requests.store', $this->thread->public_id));
    $this->get(route('threads.show', $this->thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page->where('owner', null));

    expect(ThreadAccessRequest::count())->toBe(0);
    Mail::assertNothingOutgoing();
});

it('answers a person who cannot open the repository like a missing thread when they ask for access', function () {
    Repository::factory()->create(['slug' => 'secret/repo']);
    askGitHubWhoOpensRepositories();

    $this->actingAs($this->person)->post(route('threads.access-requests.store', $this->thread->public_id))->assertNotFound();
    $this->get(route('threads.show', $this->thread))->assertNotFound()->assertInertia(fn (Assert $page) => $page->where('owner', null));

    expect(ThreadAccessRequest::count())->toBe(0);
    Mail::assertNothingOutgoing();
});

it('shows the request to the owner alone, who alone can decide it', function () {
    $guest = User::factory()->create();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $guest->id]);
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);
    $ownThread = Thread::factory()->private($this->person)->create();
    $this->mock(ThreadSecretFiles::class)->shouldReceive('for')->andReturn(['files' => ['.env.local'], 'memoryFolder' => null, 'memoryFiles' => []]);

    $this->actingAs($this->owner)->get(route('threads.show', $this->thread))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('accessRequests.requests.0.id', $request->id)
        ->where('accessRequests.requests.0.person.name', 'Sam Okafor')
        ->where('accessRequests.secretFiles', ['.env.local']));
    $row = ThreadList::for($this->owner)['needsYou'][0];
    expect($row['needsYouReason'])->toBe('access_request')->and($row['needsYouLabel'])->toBe('Sam Okafor asks for access');

    $this->actingAs($guest);
    $this->get(route('threads.show', $this->thread))->assertOk()->assertInertia(fn (Assert $page) => $page->where('accessRequests', null));
    $this->post(route('threads.access-requests.approve', [$this->thread, $request]))->assertForbidden();
    $this->post(route('threads.access-requests.decline', [$this->thread, $request]))->assertForbidden();
    expect(ThreadList::for($guest)['needsYou'])->toBe([]);

    // The person who asks cannot reach the thread, and cannot pass the request through a thread of their own.
    $this->actingAs($this->person);
    $this->post(route('threads.access-requests.approve', [$this->thread, $request]))->assertNotFound();
    $this->post(route('threads.access-requests.approve', [$ownThread, $request]))->assertNotFound();

    expect($request->fresh()->status)->toBe(ThreadAccessRequestStatus::Pending)
        ->and(ThreadShare::pluck('user_id')->all())->toBe([$guest->id]);
});

it('shares the thread on approval, keeps the other people and emails the new one once', function () {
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

it('answers the open request when the owner shares from the dialog', function () {
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);

    app(ThreadSharing::class)->apply($this->thread, $this->owner, ThreadShareMode::Everyone);

    expect($request->fresh()->status)->toBe(ThreadAccessRequestStatus::Approved);
    Mail::assertQueued(ThreadAccessGivenMail::class, 1);
});

it('lets a declined person ask again after a day, and a removed one at once', function () {
    $request = ThreadAccessRequest::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->person->id]);
    $this->actingAs($this->owner)->post(route('threads.access-requests.decline', [$this->thread, $request]))->assertRedirect();
    $this->actingAs($this->person);
    $ask = fn () => $this->post(route('threads.access-requests.store', $this->thread->public_id));
    $shows = fn (string $state) => $this->get(route('threads.show', $this->thread))->assertForbidden()->assertInertia(fn (Assert $page) => $page->where('request', $state));

    $this->travel(23)->hours();
    $ask();
    $shows('declined');
    Mail::assertNothingOutgoing();

    $this->travel(2)->hours();
    $shows('none');
    $ask();
    expect($request->fresh()->status)->toBe(ThreadAccessRequestStatus::Pending);
    Mail::assertQueued(ThreadAccessRequestedMail::class, 1);

    $request->update(['status' => ThreadAccessRequestStatus::Approved, 'decided_at' => now()]);
    $ask();
    expect(ThreadAccessRequest::sole()->status)->toBe(ThreadAccessRequestStatus::Pending);
});
