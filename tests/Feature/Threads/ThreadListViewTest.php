<?php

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
