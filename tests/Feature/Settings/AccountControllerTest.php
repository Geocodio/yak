<?php

use App\Models\Automation;
use App\Models\ThreadListView;
use App\Models\User;

test('deletes the account with the correct password', function () {
    $user = User::factory()->create(['password' => 'password']);
    $automation = Automation::factory()->create(['created_by_user_id' => $user->id, 'is_active' => true]);
    $own = ThreadListView::factory()->create(['user_id' => $user->id]);
    $shared = ThreadListView::factory()->shared()->create(['user_id' => $user->id]);
    $others = ThreadListView::factory()->create();
    $this->actingAs($user);

    $this->delete(route('account.destroy'), ['password' => 'password'])
        ->assertRedirect('/');

    expect($automation->fresh()->is_active)->toBeFalse()
        ->and(ThreadListView::query()->whereKey([$own->id, $shared->id, $others->id])->orderBy('id')->pluck('id')->all())->toBe([$shared->id, $others->id]);

    expect(User::query()->find($user->id))->toBeNull();
    $this->assertGuest();
});

test('requires the correct password to delete the account', function () {
    $user = User::factory()->create(['password' => 'password']);
    $this->actingAs($user);

    $this->delete(route('account.destroy'), ['password' => 'wrong-password'])
        ->assertSessionHasErrors('password');

    expect(User::query()->find($user->id))->not->toBeNull();
    $this->assertAuthenticated();
});
