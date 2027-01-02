<?php

use App\Actions\Repositories\RenameRepositorySlug;
use App\Enums\RepositoryPermission;
use App\Models\Repository;
use App\Models\ThreadListView;
use App\Models\User;

it('saves a view of the thread list that only its maker sees until it is shared', function () {
    $maker = User::factory()->create();

    $this->actingAs($maker)->post(route('threads.views.store'), [
        'name' => '  Yak  ', 'filter' => 'everyone', 'repos' => ['acme/yak', 'acme/yak'], 'sources' => ['github'],
    ])->assertRedirect();

    $view = ThreadListView::query()->sole();
    expect($view->name)->toBe('Yak')
        ->and($view->repos)->toBe(['acme/yak'])
        ->and($view->starters)->toBe([])
        ->and($view->is_shared)->toBeFalse();
    $this->getJson(route('threads.list'))->assertJsonPath('views.0.name', 'Yak')->assertJsonPath('views.0.isMine', true);
    $this->actingAs(User::factory()->create())->getJson(route('threads.list'))->assertJsonCount(0, 'views');
});

it('keeps the grouping, order, row details and page filters of a view, and rejects bad values', function () {
    $options = ['states' => ['needs_you'], 'pullRequests' => ['open'], 'days' => ['today'], 'isUnread' => true, 'subgroup' => 'state', 'order' => 'activity', 'details' => ['time']];
    $this->actingAs(User::factory()->create());

    $this->post(route('threads.views.store'), ['name' => 'Mine by date', 'filter' => 'mine', 'grouping' => 'date', 'options' => $options])->assertSessionHasNoErrors();

    $this->getJson(route('threads.list'))
        ->assertJsonPath('views.0.grouping', 'date')
        ->assertJsonPath('views.0.options', fn (array $stored): bool => $stored == $options);
    $this->post(route('threads.views.store'), ['name' => 'Odd', 'filter' => 'mine', 'options' => ['order' => 'size', 'subgroup' => 'none']])->assertSessionHasErrors(['options.order', 'options.subgroup']);
    $this->post(route('threads.views.store'), ['name' => '', 'filter' => 'nope'])->assertSessionHasErrors(['name', 'filter']);
});

it('hides an unshared view from a teammate, who cannot change, delete or hide it', function () {
    $view = ThreadListView::factory()->create(['name' => 'Private']);
    $this->actingAs(User::factory()->create());

    $this->patch(route('threads.views.update', $view), ['name' => 'Mine now'])->assertNotFound();
    $this->delete(route('threads.views.destroy', $view))->assertNotFound();
    $this->post(route('threads.views.hidden', $view))->assertNotFound();

    expect($view->fresh()->name)->toBe('Private');
});

it('lets anyone rename, refilter and delete a shared view', function () {
    $view = ThreadListView::factory()->shared()->create(['name' => 'Old']);
    $this->actingAs(User::factory()->create())->getJson(route('threads.list'))->assertJsonPath('views.0.isMine', false)->assertJsonPath('views.0.isShared', true);

    $this->patch(route('threads.views.update', $view), ['name' => 'New', 'repos' => ['acme/docs']])->assertRedirect();
    expect($view->fresh())->name->toBe('New')->repos->toBe(['acme/docs']);

    $this->delete(route('threads.views.destroy', $view))->assertRedirect();
    expect($view->fresh())->toBeNull();
});

it('lets only the maker stop sharing a view, and nobody hide their own', function () {
    $view = ThreadListView::factory()->shared()->create();

    $this->actingAs(User::factory()->create())->patch(route('threads.views.update', $view), ['is_shared' => false])->assertForbidden();
    expect($view->fresh()->is_shared)->toBeTrue();

    $this->actingAs($view->user)->post(route('threads.views.hidden', $view))->assertNotFound();
    $this->patch(route('threads.views.update', $view), ['is_shared' => false])->assertRedirect();
    expect($view->fresh()->is_shared)->toBeFalse();
});

it('hides a shared view for one person only, and shows it again', function () {
    $view = ThreadListView::factory()->shared()->create();
    $teammate = User::factory()->create();
    $isHidden = fn (User $user): bool => ThreadListView::listFor($user)[0]['isHidden'];

    $this->actingAs($teammate)->post(route('threads.views.hidden', $view))->assertRedirect();
    expect($isHidden($teammate))->toBeTrue()
        ->and($isHidden(User::factory()->create()))->toBeFalse();

    $this->post(route('threads.views.hidden', $view))->assertRedirect();
    expect($isHidden($teammate))->toBeFalse();
});

it('does not show a shared view that filters on a repository the viewer cannot open', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/secret']);
    askGitHubWhoOpensRepositories();
    $maker = User::factory()->create();
    $insider = User::factory()->create();
    letOpen($repository, RepositoryPermission::Read, $maker, $insider);
    ThreadListView::factory()->shared()->for($maker)->create(['repos' => ['acme/secret']]);

    expect(ThreadListView::listFor($maker->refresh()))->toHaveCount(1)
        ->and(ThreadListView::listFor($insider->refresh()))->toHaveCount(1)
        ->and(ThreadListView::listFor(User::factory()->create()))->toBe([]);
});

it('answers for a view the same way in the list and on its own routes', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/docs']);
    askGitHubWhoOpensRepositories();
    $maker = User::factory()->create();
    $reader = User::factory()->create();
    letOpen($repository, RepositoryPermission::Read, $maker, $reader);
    $view = ThreadListView::factory()->shared()->for($maker)->create(['name' => 'Docs', 'repos' => ['acme/docs']]);

    $this->actingAs(User::factory()->create());
    $this->patch(route('threads.views.update', $view), ['name' => 'New'])->assertNotFound();
    $this->post(route('threads.views.hidden', $view))->assertNotFound();
    $this->delete(route('threads.views.destroy', $view))->assertNotFound();
    expect($view->fresh()?->name)->toBe('Docs')
        ->and($view->hiddenBy()->count())->toBe(0);

    $this->actingAs($reader->refresh());
    $this->patch(route('threads.views.update', $view), ['name' => 'New'])->assertRedirect();
    $this->post(route('threads.views.hidden', $view))->assertRedirect();
    expect($view->fresh()->name)->toBe('New')
        ->and($view->hiddenBy()->count())->toBe(1);
    $this->delete(route('threads.views.destroy', $view))->assertRedirect();
    expect($view->fresh())->toBeNull();
});

it('keeps the shared views of a deleted account and removes its own ones', function () {
    $maker = User::factory()->create(['password' => 'password']);
    $shared = ThreadListView::factory()->shared()->for($maker)->create();
    $personal = ThreadListView::factory()->for($maker)->create();

    $this->actingAs($maker)->delete(route('account.destroy'), ['password' => 'password'])->assertRedirect('/');

    expect($personal->fresh())->toBeNull()
        ->and($shared->fresh()->user_id)->toBeNull()
        ->and(ThreadListView::listFor(User::factory()->create())[0]['ownerName'])->toBe('a former teammate');
});

it('points saved views at the new slug of a renamed repository', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/old']);
    $view = ThreadListView::factory()->create(['repos' => ['acme/old', 'acme/docs']]);
    $other = ThreadListView::factory()->create(['repos' => ['acme/docs']]);

    expect(app(RenameRepositorySlug::class)->handle($repository, 'acme/new'))->toBeTrue()
        ->and($view->fresh()->repos)->toBe(['acme/new', 'acme/docs'])
        ->and($other->fresh()->repos)->toBe(['acme/docs']);
});
