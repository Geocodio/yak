<?php

use App\Services\PullRequestDescription\OwnedPullRequest;

it('accepts a bot author with the app login, with or without the suffix', function (string $botLogin) {
    expect(OwnedPullRequest::isAuthoredBy(['user' => ['login' => 'yak-bot[bot]', 'type' => 'Bot']], $botLogin))->toBeTrue();
})->with(['yak-bot[bot]', 'yak-bot', 'YAK-BOT']);

it('does not accept an author with the bot login whose type is User or missing', function (array $user) {
    expect(OwnedPullRequest::isAuthoredBy(['user' => $user], 'yak-bot[bot]'))->toBeFalse();
})->with([
    'user type' => [['login' => 'yak-bot', 'type' => 'User']],
    'missing type' => [['login' => 'yak-bot[bot]']],
]);

it('does not accept a bot without a login, even when none is configured', function () {
    expect(OwnedPullRequest::isAuthoredBy(['user' => ['type' => 'Bot']], ''))->toBeFalse();
});

it('does not accept another bot', function () {
    expect(OwnedPullRequest::isAuthoredBy(['user' => ['login' => 'other[bot]', 'type' => 'Bot']], 'yak-bot[bot]'))->toBeFalse();
});
