<?php

use App\Enums\TaskStatus;
use App\Jobs\RetryYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../../Support/FinishTurnHelpers.php';

beforeEach(fn () => Queue::fake());

it('looks for the branch of a retry in a public repository without the ticket id', function () {
    $context = pendingRunYak(['external_id' => 'LINEAR-ENG-4711', 'branch_name' => null, 'pr_opened_at' => null]);
    YakTask::query()->whereKey($context['task']->id)->update(['status' => TaskStatus::Retrying->value]);
    $context['task']->refresh();
    Repository::query()->where('slug', 'test-repo')->update(['github_visibility' => 'public']);

    (new RetryYakJob($context['task'], 'CI failed'))->handle();

    expect($context['shell']->commandsMatching("git ls-remote --exit-code --heads origin 'yak/{$context['task']->public_id}'"))->toHaveCount(1)
        ->and($context['shell']->commandsMatching('LINEAR-ENG-4711'))->toBe([]);
});
