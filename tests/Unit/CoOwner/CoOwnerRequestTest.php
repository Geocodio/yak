<?php

use App\Enums\CoOwnerRequestStatus;
use App\Models\User;

it('counts every status but pending as resolved', function (CoOwnerRequestStatus $status): void {
    expect($status->isResolved())->toBe($status !== CoOwnerRequestStatus::Pending);
})->with(CoOwnerRequestStatus::cases());

it('knows from the GitHub id whether a person linked GitHub', function (): void {
    $linked = new User;
    $linked->github_id = 4242;

    expect($linked->hasLinkedGitHub())->toBeTrue()
        ->and((new User)->hasLinkedGitHub())->toBeFalse();
});
