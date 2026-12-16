<?php

use App\Models\User;

function profileGitHub(User $user): ?array
{
    test()->actingAs($user);

    return test()->get(route('profile.edit'))->viewData('page')['props']['profile']['github'] ?? null;
}

it('says whether pull requests open as the person', function () {
    $user = User::factory()->withGitHub()->create();

    expect(profileGitHub($user))->toMatchArray(['login' => 'amorgan', 'opensPullRequestsAsYou' => false]);

    $user->forceFill(['github_access_token' => 'ghu_secret'])->save();
    $github = profileGitHub($user);

    expect($github)->toMatchArray(['opensPullRequestsAsYou' => true])
        ->and(json_encode($github))->not->toContain('ghu_secret');
});

it('sends no GitHub card data for an unlinked person', function () {
    expect(profileGitHub(User::factory()->create()))->toBeNull();
});
