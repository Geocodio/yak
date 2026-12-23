<?php

use App\Actions\Repositories\RenameRepositorySlug;
use App\Models\Repository;
use App\Models\ThreadListView;
use App\Models\User;

test('a person saves a view of the thread list, and it is theirs alone until shared', function () {
    $maker = User::factory()->create();
    $teammate = User::factory()->create();

    $this->actingAs($maker)->post(route('threads.views.store'), [
        'name' => '  Yak  ',
        'filter' => 'everyone',
        'repos' => ['acme/yak', 'acme/yak'],
        'sources' => ['github'],
    ])->assertRedirect();

    $view = ThreadListView::query()->sole();
    expect($view->name)->toBe('Yak')
        ->and($view->repos)->toBe(['acme/yak'])
        ->and($view->starters)->toBe([])
        ->and($view->is_shared)->toBeFalse();

    $this->actingAs($maker)->getJson(route('threads.list'))->assertJsonPath('views.0.name', 'Yak')->assertJsonPath('views.0.isMine', true);
    $this->actingAs($teammate)->getJson(route('threads.list'))->assertJsonCount(0, 'views');
});

test('a view keeps its grouping, order, row details and the filters the page applies', function () {
    $user = User::factory()->create();
    $options = ['states' => ['needs_you'], 'pullRequests' => ['open'], 'days' => ['today'], 'isUnread' => true, 'subgroup' => 'state', 'order' => 'activity', 'details' => ['time']];

    $this->actingAs($user)->post(route('threads.views.store'), ['name' => 'Mine by repository', 'filter' => 'mine', 'grouping' => 'repo', 'options' => $options])->assertSessionHasNoErrors();

    $this->getJson(route('threads.list'))->assertJsonPath('views.0.grouping', 'repo')->assertJsonPath('views.0.options', fn (array $stored): bool => $stored == $options);

    $this->post(route('threads.views.store'), ['name' => 'Odd', 'filter' => 'mine', 'options' => ['order' => 'size', 'subgroup' => 'none']])->assertSessionHasErrors(['options.order', 'options.subgroup']);
});

test('a view needs a name and a known tab', function () {
    $this->actingAs(User::factory()->create())
        ->post(route('threads.views.store'), ['name' => '', 'filter' => 'nope'])
        ->assertSessionHasErrors(['name', 'filter']);
});

test('a teammate cannot see, change or delete a view that is not shared', function () {
    $view = ThreadListView::factory()->create();
    $this->actingAs(User::factory()->create());

    $this->patch(route('threads.views.update', $view), ['name' => 'Mine now'])->assertNotFound();
    $this->delete(route('threads.views.destroy', $view))->assertNotFound();
    expect($view->fresh()->name)->not->toBe('Mine now');
});

test('anyone can rename, refilter and delete a shared view', function () {
    $view = ThreadListView::factory()->shared()->create(['name' => 'Old']);
    $teammate = User::factory()->create();

    $this->actingAs($teammate)->getJson(route('threads.list'))->assertJsonPath('views.0.isMine', false)->assertJsonPath('views.0.isShared', true);

    $this->patch(route('threads.views.update', $view), ['name' => 'New', 'repos' => ['acme/docs']])->assertRedirect();
    expect($view->fresh())->name->toBe('New')->repos->toBe(['acme/docs']);

    $this->delete(route('threads.views.destroy', $view))->assertRedirect();
    expect($view->fresh())->toBeNull();
});

test('only the maker can stop sharing a view', function () {
    $view = ThreadListView::factory()->shared()->create();

    $this->actingAs(User::factory()->create())
        ->patch(route('threads.views.update', $view), ['is_shared' => false])
        ->assertForbidden();
    expect($view->fresh()->is_shared)->toBeTrue();

    $this->actingAs($view->user)
        ->patch(route('threads.views.update', $view), ['is_shared' => false])
        ->assertRedirect();
    expect($view->fresh()->is_shared)->toBeFalse();
});

test('a person hides a teammate shared view for themselves and shows it again', function () {
    $view = ThreadListView::factory()->shared()->create();
    $teammate = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($teammate)->post(route('threads.views.hidden', $view))->assertRedirect();
    $this->actingAs($teammate)->getJson(route('threads.list'))->assertJsonPath('views.0.isHidden', true);
    $this->actingAs($other)->getJson(route('threads.list'))->assertJsonPath('views.0.isHidden', false);

    $this->actingAs($teammate)->post(route('threads.views.hidden', $view))->assertRedirect();
    $this->actingAs($teammate)->getJson(route('threads.list'))->assertJsonPath('views.0.isHidden', false);
});

test('a person cannot hide their own view or a private one', function () {
    $mine = ThreadListView::factory()->shared()->create();
    $private = ThreadListView::factory()->create();

    $this->actingAs($mine->user)->post(route('threads.views.hidden', $mine))->assertNotFound();
    $this->actingAs($mine->user)->post(route('threads.views.hidden', $private))->assertNotFound();
});

test('deleting an account keeps the views it shared and removes its personal ones', function () {
    $maker = User::factory()->create(['password' => 'password']);
    $shared = ThreadListView::factory()->shared()->for($maker)->create();
    $personal = ThreadListView::factory()->for($maker)->create();

    $this->actingAs($maker)->delete(route('account.destroy'), ['password' => 'password'])->assertRedirect('/');

    expect($personal->fresh())->toBeNull()
        ->and($shared->fresh()->user_id)->toBeNull();
    $this->actingAs(User::factory()->create())->getJson(route('threads.list'))
        ->assertJsonPath('views.0.id', $shared->id)
        ->assertJsonPath('views.0.ownerName', 'a former teammate');
});

test('renaming a repository points saved views at the new slug', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/old']);
    $view = ThreadListView::factory()->create(['repos' => ['acme/old', 'acme/docs']]);
    $other = ThreadListView::factory()->create(['repos' => ['acme/docs']]);

    expect(app(RenameRepositorySlug::class)->handle($repository, 'acme/new'))->toBeTrue()
        ->and($view->fresh()->repos)->toBe(['acme/new', 'acme/docs'])
        ->and($other->fresh()->repos)->toBe(['acme/docs']);
});
