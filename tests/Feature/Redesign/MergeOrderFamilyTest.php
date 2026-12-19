<?php

use App\Enums\ThreadVisibility;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\PullRequests\SiblingBlock;

function pullRequestFamily(): array
{
    foreach (['acme/app', 'acme/website'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug]);
    }

    $root = Thread::factory()->create(['title' => 'Launch the widget', 'repo' => 'acme/app']);
    $first = Thread::factory()->child($root)->create(['repo' => 'acme/app']);
    $second = Thread::factory()->child($root)->create(['repo' => 'acme/website']);
    $app = ThreadRepository::factory()->for($first)->withPullRequest(7)->create(['repo' => 'acme/app', 'pull_request_title' => 'Widget API', 'merge_position' => 1]);
    $website = ThreadRepository::factory()->for($second)->create(['repo' => 'acme/website', 'merge_position' => 2]);

    return [$root, $first, $second, $app, $website];
}

it('the merge order covers the whole family and keeps rows without a pull request', function () {
    [, $first, $second, $app, $website] = pullRequestFamily();

    expect(app(MergeOrder::class)->forStack($second)->pluck('id')->all())->toBe([$app->id, $website->id]);
});

it('leaves out sub-threads that work on the parent branch of the same repository', function () {
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $root = Thread::factory()->create(['repo' => 'acme/app']);
    $helper = Thread::factory()->child($root)->create(['repo' => 'acme/app']);
    $part = Thread::factory()->child($root)->create(['repo' => 'acme/app', 'opens_pull_request' => true]);
    $mine = ThreadRepository::factory()->for($root)->withPullRequest(619)->create(['repo' => 'acme/app']);
    ThreadRepository::factory()->for($helper)->create(['repo' => 'acme/app']);
    $partRow = ThreadRepository::factory()->for($part)->create(['repo' => 'acme/app']);

    expect(app(MergeOrder::class)->forStack($helper)->pluck('id')->all())->toBe([$mine->id, $partRow->id])
        ->and(app(SiblingBlock::class)->render($root, $mine))->toContain('1. acme/app#619 (this pull request)')
        ->toContain('2. acme/app not opened yet')
        ->not->toContain('3.');
});

it('Related pull requests says not opened yet', function () {
    [, $first, , $app] = pullRequestFamily();

    $text = app(SiblingBlock::class)->render($first, $app);

    expect($text)->toContain('1. acme/app#7 Widget API (this pull request)')
        ->toContain('2. acme/website not opened yet')
        ->toContain('Merge after acme/app#7');
});

it('a sub-thread pull request links to its main thread', function () {
    [$root, $first, , $app] = pullRequestFamily();

    expect(app(SiblingBlock::class)->render($first, $app))->toContain('Part of [a larger change in Yak](' . route('threads.show', $root) . ')');
});

it('no text that Yak writes to GitHub holds the title of another thread', function () {
    [$root, $first, $second, $app, $website] = pullRequestFamily();
    $root->forceFill(['title' => 'Ship [x](https://evil.example) <img src=x> now'])->save();
    $second->forceFill(['title' => 'Second <b>part</b> [y](https://evil.example)'])->save();

    foreach ([[$first, $app], [$second, $website]] as [$thread, $row]) {
        $text = app(SiblingBlock::class)->render($thread->fresh(), $row);

        expect($text)->not->toContain('evil.example')->not->toContain('<img')->not->toContain('<b>')->not->toContain('Ship')->not->toContain('Second');
    }
});

it('a private main thread is not named', function () {
    [$root, $first, , $app] = pullRequestFamily();
    $root->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id])->save();

    $text = app(SiblingBlock::class)->render($first->fresh(), $app);

    expect($text)->not->toContain('Launch the widget')->not->toContain('Part of')->not->toContain('Widget API');
});

it('the header numbers leave out a pull request the viewer cannot open', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $root = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);
    $child = Thread::factory()->child($root)->create();
    ThreadRepository::factory()->for($child)->withPullRequest(9)->create(['repo' => 'acme/app']);

    expect(PullRequestLinkData::forFamily($root, $owner))->toHaveCount(1)
        ->and(PullRequestLinkData::forFamily($child, $stranger))->toBe([]);

    ThreadShare::query()->create(['thread_id' => $root->id, 'user_id' => $stranger->id]);

    expect(PullRequestLinkData::forFamily($child, $stranger)[0])->toMatchArray(['number' => 9, 'state' => 'open', 'ciStatus' => 'none', 'repo' => 'acme/app']);
});

it('the family pull requests sit in merge order with their state', function () {
    $viewer = User::factory()->create();
    [$root, , $second, , $website] = pullRequestFamily();
    $website->forceFill(['pull_request_number' => 3, 'pull_request_url' => 'https://github.com/acme/website/pull/3', 'pull_request_state' => 'open', 'pull_request_is_draft' => true, 'ci_status' => 'running', 'merge_position' => 0])->save();

    $links = PullRequestLinkData::forFamily($root, $viewer);

    expect(array_column($links, 'number'))->toBe([3, 7])
        ->and($links[0])->toMatchArray(['state' => 'draft', 'ciStatus' => 'pending']);
});
