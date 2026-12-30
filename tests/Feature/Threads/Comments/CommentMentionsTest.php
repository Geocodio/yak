<?php

use App\Models\Thread;
use App\Models\ThreadComment;
use App\Models\ThreadEvent;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Push\ThreadPresence;
use App\Services\Push\ThreadPushNotification;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadComments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakePushEndpoint;

/** A team thread, Priya who comments and Jonas who has push turned on for a phone. */
function commentMentionWorld(): array
{
    Notification::fake();
    test()->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse()->byDefault();
    $push = FakePushEndpoint::install();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $push->subscription($jonas);

    return [Thread::factory()->create(), $priya, $jonas, $push];
}

/** @return array{0: list<int>, 1: string} the mentioned ids and the HTML of the comment's event */
function commentMentionsOf(Thread $thread, User $author, string $body): array
{
    $comment = app(ThreadComments::class)->add($thread, $author, $body);
    $event = ThreadEvent::query()->where('thread_id', $thread->id)->where('type', 'comment')->orderByDesc('sequence')->first();

    return [$comment->mentions, $event->payload['html']];
}

it('stores a repeated send key once and pushes the mentioned person once', function (): void {
    [$thread, $priya, $jonas] = commentMentionWorld();
    $input = ['body' => '@Jonas Lund can you check', 'send_key' => '0b9c3e0e-6d5c-4d7e-9b7a-2f5d1c6a9e11'];

    foreach ([1, 2] as $attempt) {
        $this->actingAs($priya)->postJson(route('threads.comments.store', $thread), $input)->assertOk()->assertExactJson(['status' => 'sent']);
    }

    $comment = ThreadComment::query()->sole();
    $event = ThreadEvent::query()->where('type', 'comment')->sole();
    $sent = Notification::sent($jonas, ThreadPushNotification::class);

    expect($sent)->toHaveCount(1)
        ->and($sent->first()->payload['event'])->toBe('mention')
        ->and($sent->first()->payload['body'])->toBe('Priya mentioned you: @Jonas Lund can you check')
        ->and($sent->first()->payload['url'])->toEndWith("#comment-{$comment->id}")
        ->and($sent->first()->payload['tag'])->toBe("comment-{$comment->id}")
        ->and($comment->mentions)->toBe([$jonas->id])
        ->and($event->payload['mentions'][0]['id'])->toBe($jonas->id)
        ->and($event->payload['html'])->toContain('<mark data-mention>@Jonas Lund</mark>');
});

it('matches the longest name, and only where an at sign starts a word outside code and addresses', function (): void {
    $thread = Thread::factory()->create();
    $author = User::factory()->create(['name' => 'Priya Nair']);
    $sam = User::factory()->create(['name' => 'Sam'])->id;
    $full = User::factory()->create(['name' => 'Sam Example'])->id;
    $expected = [
        '@Sam Example hi' => [$full],
        '@Sam, hi' => [$sam],
        '@Samuel' => [],
        '@Sam Example and @Sam' => [$full, $sam],
        '@sam example hi' => [$full],
        'mail jo@Sam.example' => [],
        'see https://example.test/@Sam for details' => [],
        'install @sam/widgets first' => [],
        'mail first_@Sam.example' => [],
        'see https://example.test/user_@Sam' => [],
        'mail a*@Sam.example.com' => [],
        'call __init__@Sam' => [],
        'write `x = *@Sam` here' => [],
        "```\nx = *@Sam\n```" => [],
        '**@Sam Example** hi' => [$full],
        '*@Sam* hi' => [$sam],
        '_@Sam_ hi' => [$sam],
        '***@Sam Example*** hi' => [$full],
        '(@Sam) and "@Sam Example"' => [$full, $sam],
    ];
    $found = [];

    foreach (array_keys($expected) as $body) {
        $found[$body] = app(ThreadComments::class)->add($thread, $author, $body)->mentions;
    }

    expect($found)->toBe($expected);
});

it('marks what was typed once each, inside bold and italics, and leaves web addresses alone', function (): void {
    $thread = Thread::factory()->create();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $expected = [
        '@jonas can you check' => '<mark data-mention>@jonas</mark>',
        '@Jonas Lund first, then @Jonas Lund again' => '<mark data-mention>@Jonas Lund</mark> first, then <mark data-mention>@Jonas Lund</mark> again',
        '@Jonas Lund and also @Jonas' => '<mark data-mention>@Jonas Lund</mark> and also <mark data-mention>@Jonas</mark>',
        '@Jonasson hi and @Jonas' => '@Jonasson hi and <mark data-mention>@Jonas</mark>',
        '**@Jonas** hi' => '<strong><mark data-mention>@Jonas</mark></strong>',
        '_@Jonas Lund_ hi' => '<em><mark data-mention>@Jonas Lund</mark></em>',
    ];

    foreach ($expected as $body => $html) {
        [$mentions, $rendered] = commentMentionsOf($thread, $priya, $body);

        expect($mentions)->toBe([$jonas->id])->and($rendered)->toContain($html);
    }

    [, $html] = commentMentionsOf($thread, $priya, 'see https://example.test/@Jonas for details, @Jonas');

    expect($html)->toContain('href="https://example.test/@Jonas"')
        ->and($html)->toContain(', <mark data-mention>@Jonas</mark>')
        ->and(substr_count($html, '<mark data-mention>'))->toBe(1);
});

it('names nobody by a first name that two people share, unless one of them writes it', function (): void {
    [$thread, $priya, , $push] = commentMentionWorld();
    $kim = User::factory()->create(['name' => 'Jonas Kim']);

    expect(commentMentionsOf($thread, $priya, '@Jonas look')[0])->toBe([])
        ->and(commentMentionsOf($thread, $priya, '@Jonas Kim look')[0])->toBe([$kim->id]);

    $push->subscription($kim);
    Notification::fake();
    [$mentions, $html] = commentMentionsOf($thread, User::query()->where('name', 'Jonas Lund')->sole(), '@Jonas look');

    expect($mentions)->toBe([$kim->id])->and($html)->toContain('<mark data-mention>@Jonas</mark>');
    Notification::assertSentToTimes($kim, ThreadPushNotification::class, 1);
});

it('mentions only people who can see a private thread, never the author', function (): void {
    [$thread, $priya, $jonas, $push] = commentMentionWorld();
    $thread = Thread::factory()->private($priya)->create();
    $push->subscription($priya);

    [$mentions, $html] = commentMentionsOf($thread, $priya, '@Jonas Lund are you there, note to self @Priya Nair');

    expect($mentions)->toBe([])->and($html)->not->toContain('<mark');
    Notification::assertNothingSent();

    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $jonas->id]);
    User::factory()->create(['name' => 'Jonas Berg']);

    // Jonas Berg cannot see the thread: the first name stays unique, and his full name still does not mean Jonas Lund.
    [$mentions, $html] = commentMentionsOf($thread, $priya, 'ask @Jonas Berg from the other team');

    expect($mentions)->toBe([])->and($html)->not->toContain('<mark');
    Notification::assertNothingSent();

    expect(commentMentionsOf($thread, $priya, '@Jonas Bergen is not a person here')[0])->toBe([$jonas->id]);
    Notification::assertSentToTimes($jonas, ThreadPushNotification::class, 1);

    $second = User::factory()->create(['name' => 'Jonas Author']);
    ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $second->id]);

    expect(commentMentionsOf($thread, $second, '@Jonas look')[0])->toBe([$jonas->id]);
});

it('does not push a person who has the thread open or turned mentions off', function (): void {
    [$thread, $priya, $jonas] = commentMentionWorld();
    $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnTrue();
    app(ThreadComments::class)->add($thread, $priya, '@Jonas Lund look');

    $this->mock(ThreadPresence::class)->shouldReceive('isViewing')->andReturnFalse();
    $jonas->setPushPreferences(['mention' => false]);
    app(ThreadComments::class)->add($thread, $priya, '@Jonas Lund again');

    Notification::assertNothingSent();
});

it('reads no user for a comment without an at sign', function (): void {
    $thread = Thread::factory()->create();
    $priya = User::factory()->create();
    $userSelects = [];
    DB::listen(function ($query) use (&$userSelects): void {
        if (preg_match('/^select .*from [`"]users[`"]/i', $query->sql) === 1) {
            $userSelects[] = $query->sql;
        }
    });

    app(ThreadComments::class)->add($thread, $priya, 'No names here');

    expect($userSelects)->toBe([]);
});

it('offers the at menu everyone but the viewer, and only to who can see and drive the thread', function (): void {
    [$priya, $jonas] = User::factory()->count(2)->create()->all();
    $thread = Thread::factory()->create();
    $people = fn (User $viewer, Thread $of) => $this->actingAs($viewer)->getJson(route('threads.people.index', $of));

    expect(array_column($people($priya, $thread)->assertOk()->json('people'), 'id'))->toBe([$jonas->id]);
    $people($jonas, Thread::factory()->private($priya)->create())->assertNotFound();

    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());
    $people($priya, $thread)->assertForbidden();
});
