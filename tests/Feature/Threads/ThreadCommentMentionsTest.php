<?php

use App\Enums\ThreadVisibility;
use App\Http\Resources\ThreadMessagesData;
use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPushNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakePushEndpoint;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

beforeEach(function () {
    Notification::fake();
    $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse()->byDefault();
    $this->push = FakePushEndpoint::install();
    [$this->thread] = threadWithTask();
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
    $this->jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $this->push->subscription($this->jonas);
});

function commentAs(User $author, Thread $thread, string $body): void
{
    test()->actingAs($author)->postJson(route('threads.comments.store', $thread), ['body' => $body])->assertOk();
}

function mentionNotifications(User $user)
{
    return Notification::sent($user, ThreadPushNotification::class);
}

it("notifies a mentioned teammate once with the comment's start", function () {
    commentAs($this->priya, $this->thread, '@Jonas Lund can you check');

    $comment = ThreadComment::query()->sole();
    $notifications = mentionNotifications($this->jonas);
    $event = ThreadEvent::query()->where('type', 'comment')->sole();

    expect($notifications)->toHaveCount(1)
        ->and($notifications->first()->payload['event'])->toBe('mention')
        ->and($notifications->first()->payload['body'])->toBe('Priya mentioned you: @Jonas Lund can you check')
        ->and($notifications->first()->payload['url'])->toEndWith("#comment-{$comment->id}")
        ->and($notifications->first()->payload['tag'])->toBe("comment-{$comment->id}")
        ->and($comment->mentions)->toBe([$this->jonas->id])
        ->and($event->payload['mentions'][0]['id'])->toBe($this->jonas->id)
        ->and($event->payload['html'])->toContain('<mark data-mention>@Jonas Lund</mark>');
});

it('notifies once for a repeated send key', function () {
    $key = '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11';

    foreach ([1, 2] as $attempt) {
        $this->actingAs($this->priya)->postJson(route('threads.comments.store', $this->thread), ['body' => '@Jonas Lund hi', 'send_key' => $key])->assertOk();
    }

    expect(mentionNotifications($this->jonas))->toHaveCount(1);
});

it('does not notify someone who cannot see a private thread', function () {
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id])->save();

    commentAs($this->priya, $this->thread, '@Jonas Lund are you there');

    expect(mentionNotifications($this->jonas))->toHaveCount(0)
        ->and(ThreadComment::query()->sole()->mentions)->toBe([])
        ->and(ThreadEvent::query()->where('type', 'comment')->sole()->payload['html'])->not->toContain('<mark');

    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->jonas->id]);
    commentAs($this->priya, $this->thread, '@Jonas Lund now you can');

    expect(mentionNotifications($this->jonas))->toHaveCount(1);
});

it('does not notify the author', function () {
    $this->push->subscription($this->priya);

    commentAs($this->priya, $this->thread, 'Note to self: @Priya Nair');

    expect(mentionNotifications($this->priya))->toHaveCount(0)->and(ThreadComment::query()->sole()->mentions)->toBe([]);
});

it('matches the longest name', function (string $body, array $expected) {
    $sam = User::factory()->create(['name' => 'Sam']);
    $samExample = User::factory()->create(['name' => 'Sam Example']);
    $byName = ['Sam' => $sam->id, 'Sam Example' => $samExample->id];

    commentAs($this->priya, $this->thread, $body);

    expect(ThreadComment::query()->sole()->mentions)->toBe(array_map(fn (string $name): int => $byName[$name], $expected));
})->with([
    'the full name wins' => ['@Sam Example hi', ['Sam Example']],
    'a comma ends a name' => ['@Sam, hi', ['Sam']],
    'a longer word is nobody' => ['@Samuel', []],
    'both people' => ['@Sam Example and @Sam', ['Sam Example', 'Sam']],
    'case does not matter' => ['@sam example hi', ['Sam Example']],
    'not inside an email address' => ['mail jo@Sam.example', []],
    'not inside a web address' => ['see https://example.test/@Sam for details', []],
    'not a scoped package name' => ['install @sam/widgets first', []],
    'not after a word and an underscore' => ['mail first_@Sam.example', []],
    'not in a web address after an underscore' => ['see https://example.test/user_@Sam', []],
    'not after a word and a star' => ['mail a*@Sam.example.com', []],
    'not after a dunder name' => ['call __init__@Sam', []],
    'not in a code span' => ['write `x = *@Sam` here', []],
    'not in a code fence' => ["```\nx = *@Sam\n```", []],
    'in bold' => ['**@Sam Example** hi', ['Sam Example']],
    'in italics with a star' => ['*@Sam* hi', ['Sam']],
    'in italics' => ['_@Sam_ hi', ['Sam']],
    'in bold italics' => ['***@Sam Example*** hi', ['Sam Example']],
    'after an opening bracket or quote' => ['(@Sam) and "@Sam Example"', ['Sam Example', 'Sam']],
]);

it('notifies the one person with that first name and marks what was typed', function () {
    commentAs($this->priya, $this->thread, '@jonas can you check');

    $event = ThreadEvent::query()->where('type', 'comment')->sole();

    expect(mentionNotifications($this->jonas))->toHaveCount(1)
        ->and(ThreadComment::query()->sole()->mentions)->toBe([$this->jonas->id])
        ->and($event->payload['html'])->toContain('<mark data-mention>@jonas</mark>');
});

it('marks each mention once, also when it is typed twice or as a full name and a first name', function (string $body, string $html) {
    commentAs($this->priya, $this->thread, $body);

    expect(ThreadEvent::query()->where('type', 'comment')->sole()->payload['html'])->toContain($html);
})->with([
    'the full name twice' => ['@Jonas Lund first, then @Jonas Lund again', '<mark data-mention>@Jonas Lund</mark> first, then <mark data-mention>@Jonas Lund</mark> again'],
    'the full name, then the first name' => ['@Jonas Lund and also @Jonas', '<mark data-mention>@Jonas Lund</mark> and also <mark data-mention>@Jonas</mark>'],
    'not a longer word' => ['@Jonasson hi and @Jonas', '@Jonasson hi and <mark data-mention>@Jonas</mark>'],
]);

it('leaves a web address with an at sign in it alone and marks only text', function () {
    commentAs($this->priya, $this->thread, 'see https://example.test/@Jonas for details, @Jonas');

    $html = ThreadEvent::query()->where('type', 'comment')->sole()->payload['html'];

    expect(mentionNotifications($this->jonas))->toHaveCount(1)
        ->and($html)->toContain('href="https://example.test/@Jonas"')
        ->and(substr_count($html, '<mark data-mention>'))->toBe(1)
        ->and($html)->toContain(', <mark data-mention>@Jonas</mark>');
});

it('notifies nobody by a first name two people who can see the thread share, but the full name still works', function () {
    $jonasKim = User::factory()->create(['name' => 'Jonas Kim']);
    $this->push->subscription($jonasKim);

    commentAs($this->priya, $this->thread, '@Jonas look');

    expect(ThreadComment::query()->sole()->mentions)->toBe([]);

    commentAs($this->priya, $this->thread, '@Jonas Kim look');

    expect(ThreadComment::query()->latest('id')->first()->mentions)->toBe([$jonasKim->id]);
});

it('counts people who cannot see a private thread, but not the author, when it checks a first name is unique', function () {
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id])->save();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->jonas->id]);
    User::factory()->create(['name' => 'Jonas Outsider']);

    commentAs($this->priya, $this->thread, '@Jonas look');

    expect(ThreadComment::query()->sole()->mentions)->toBe([$this->jonas->id]);

    $authorJonas = User::factory()->create(['name' => 'Jonas Author']);
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $authorJonas->id]);
    commentAs($authorJonas, $this->thread, '@Jonas look');

    expect(ThreadComment::query()->latest('id')->first()->mentions)->toBe([$this->jonas->id]);
});

it('lets a person write the first name they share with another and reach that other person', function () {
    $samOne = User::factory()->create(['name' => 'Sam One']);
    $samTwo = User::factory()->create(['name' => 'Sam Two']);
    $this->push->subscription($samTwo);

    commentAs($samOne, $this->thread, '@Sam look');

    expect(ThreadComment::query()->sole()->mentions)->toBe([$samTwo->id])
        ->and(mentionNotifications($samTwo))->toHaveCount(1)
        ->and(ThreadEvent::query()->where('type', 'comment')->sole()->payload['html'])->toContain('<mark data-mention>@Sam</mark>');
});

it('marks a mention in bold or italics', function (string $body, string $html) {
    commentAs($this->priya, $this->thread, $body);

    expect(ThreadEvent::query()->where('type', 'comment')->sole()->payload['html'])->toContain($html);
})->with([
    'bold' => ['**@Jonas** hi', '<strong><mark data-mention>@Jonas</mark></strong>'],
    'italics' => ['_@Jonas Lund_ hi', '<em><mark data-mention>@Jonas Lund</mark></em>'],
]);

it('does not take the first name of another Yak user\'s full name as a mention', function () {
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->priya->id])->save();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $this->jonas->id]);
    User::factory()->create(['name' => 'Jonas Berg']);

    commentAs($this->priya, $this->thread, 'ask @Jonas Berg from the other team');

    expect(ThreadComment::query()->sole()->mentions)->toBe([])
        ->and(mentionNotifications($this->jonas))->toHaveCount(0)
        ->and(ThreadEvent::query()->where('type', 'comment')->sole()->payload['html'])->not->toContain('<mark');

    commentAs($this->priya, $this->thread, '@Jonas Bergen is not a person here');

    expect(ThreadComment::query()->latest('id')->first()->mentions)->toBe([$this->jonas->id]);
});

it('skips a person who has the thread open or turned mentions off', function () {
    $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue();
    commentAs($this->priya, $this->thread, '@Jonas Lund look');

    expect(mentionNotifications($this->jonas))->toHaveCount(0);

    $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse();
    $this->jonas->setPushPreferences(['mention' => false]);
    commentAs($this->priya, $this->thread, '@Jonas Lund again');

    expect(mentionNotifications($this->jonas))->toHaveCount(0);
});

it('runs no user query for a comment without an at sign', function () {
    $selectsOnUsers = 0;
    DB::listen(function ($query) use (&$selectsOnUsers) {
        if (str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, 'from "users"')) {
            $selectsOnUsers++;
        }
    });

    commentAs($this->priya, $this->thread, 'No names here');

    expect($selectsOnUsers)->toBe(0);
});

it('marks no mention after a word and a mark, nor inside code, when it wraps the rendered text', function () {
    expect(ThreadMessagesData::markNames('<p>first_@Jonas, **@Jonas** and <code>x = *@Jonas</code></p>', ['Jonas']))
        ->toBe('<p>first_@Jonas, **<mark data-mention>@Jonas</mark>** and <code>x = *@Jonas</code></p>');
});
