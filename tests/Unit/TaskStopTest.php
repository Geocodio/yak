<?php

use App\DataTransferObjects\TaskStop;
use App\Enums\StopKind;

it('tells what stopped a task, without internal vocabulary', function (TaskStop $stop, StopKind $kind, string $summary, ?string $ask = null, bool $canContinueAsIs = false) {
    expect($stop->kind)->toBe($kind)
        ->and($stop->summary)->toBe($summary)
        ->and($stop->ask)->toBe($ask)
        ->and($stop->canContinueAsIs)->toBe($canContinueAsIs)
        ->and($stop->detail)->toBe('d');

    foreach (['—', 'sandbox', 'snapshot', 'template', '#'] as $forbidden) {
        expect($stop->summary)->not->toContain($forbidden);
    }
})->with([
    'workspace refresh' => [fn () => TaskStop::refreshingWorkspace('acme/app', 'd'), StopKind::YakRetrying, "Yak's workspace for acme/app needed a refresh after an update, so this is paused while that runs."],
    'failed setup' => [fn () => TaskStop::setupFailed('acme/app', 'd'), StopKind::YakStopped, "Yak couldn't get its workspace for acme/app ready, so it stopped before starting."],
    'checks never reported' => [fn () => TaskStop::ciNeverReported(45, 'd'), StopKind::YakStopped, "CI on Yak's change didn't report back within 45 minutes, so Yak stopped waiting."],
    'checks keep failing' => [fn () => TaskStop::ciStillFailing(3, ['lint', 'tests'], 'd'), StopKind::YakStopped, "Yak's change still fails CI after 3 tries (failing: lint, tests)."],
    'checks keep failing, none named' => [fn () => TaskStop::ciStillFailing(2, [], 'd'), StopKind::YakStopped, "Yak's change still fails CI after 2 tries."],
    'problem on the Yak side' => [fn () => TaskStop::yakSideProblem('d'), StopKind::YakStopped, 'Yak ran into a problem on its side and stopped before finishing.'],
    'deploy pause' => [fn () => TaskStop::deployPaused('d'), StopKind::YakRetrying, 'Yak was restarted for an update while working on this.'],
    'size limit' => [fn () => TaskStop::sizeLimit('d'), StopKind::NeedsYou, "This turned out bigger than Yak's limit for a single task.", 'a narrower scope', true],
    'unknown repository' => [fn () => TaskStop::repositoryUnknown(['a/b', 'c/d'], 'd'), StopKind::NeedsYou, "Yak couldn't tell which repository this is for.", 'the repository name (one of: a/b, c/d)'],
    'no active repository' => [fn () => TaskStop::repositoryUnknown([], 'd'), StopKind::NeedsYou, "Yak couldn't tell which repository this is for.", 'the repository name'],
]);
