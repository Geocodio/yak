<?php

use App\Models\BranchDeployment;
use App\Models\DatasetClone;
use App\Models\Thread;

it('names a clone volume after the kind and number of its owner, in the form the sweep matches', function (string $model, string $name): void {
    $owner = (new $model)->forceFill(['id' => 42]);

    expect(DatasetClone::volumeNameFor($owner))->toBe($name)
        ->and(preg_match(DatasetClone::VOLUME_NAME_PATTERN, $name))->toBe(1)
        ->and(preg_match(DatasetClone::VOLUME_NAME_PATTERN, $name . DatasetClone::NEXT_SUFFIX))->toBe(1);
})->with([
    'thread' => [Thread::class, 'yak-clone-thread-42'],
    'preview' => [BranchDeployment::class, 'yak-clone-preview-42'],
]);

it('matches no other volume name as a clone', function (string $name): void {
    expect(preg_match(DatasetClone::VOLUME_NAME_PATTERN, $name))->toBe(0);
})->with(['yak-data-1-demo', 'yak-clone-thread-', 'yak-clone-thread-5x', 'yak-clone-thread-5-old', 'yak-clone-task-5', 'my-yak-clone-thread-5']);
