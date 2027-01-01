<?php

use App\Exceptions\ThreadActionRefused;

it('keeps every task refusal code stable for the apps', function () {
    expect([
        ThreadActionRefused::NOTHING_TO_PUBLISH, ThreadActionRefused::CI_NOT_FAILING, ThreadActionRefused::TASK_NOT_RETRYABLE,
        ThreadActionRefused::TASK_NOT_CANCELLABLE, ThreadActionRefused::NOT_A_REVIEW, ThreadActionRefused::REVIEW_ALREADY_QUEUED,
        ThreadActionRefused::PULL_REQUEST_UNKNOWN, ThreadActionRefused::GITHUB_UNAVAILABLE, ThreadActionRefused::NOTHING_TO_RENDER,
        ThreadActionRefused::TASK_NOT_REROUTABLE,
    ])->toBe([
        'nothing_to_publish', 'ci_not_failing', 'task_not_retryable', 'task_not_cancellable', 'not_a_review',
        'review_already_queued', 'pull_request_unknown', 'github_unavailable', 'nothing_to_render', 'task_not_reroutable',
    ]);
});
