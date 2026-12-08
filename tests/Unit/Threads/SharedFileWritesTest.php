<?php

use App\Services\Threads\SharedFileWrites;

/**
 * @param  array<string, mixed>|string  $result
 * @return array<string, mixed>
 */
function toolResultLine(array|string $result): array
{
    return ['type' => 'user', 'message' => ['role' => 'user', 'content' => []], 'tool_use_result' => $result];
}

it('names a file written by Write', function () {
    $line = toolResultLine(['type' => 'create', 'filePath' => '/workspace/.yak-artifacts/shared/board.html', 'content' => '<h1>Hi</h1>']);

    expect(SharedFileWrites::nameFrom($line))->toBe('board.html');
});

it('names a file changed by Edit', function () {
    $line = toolResultLine(['filePath' => '/workspace/app/.yak-artifacts/shared/deal board.html', 'oldString' => 'a', 'newString' => 'b']);

    expect(SharedFileWrites::nameFrom($line))->toBe('deal board.html');
});

it('ignores a Read of a shared file', function () {
    $line = toolResultLine(['type' => 'text', 'file' => ['filePath' => '/workspace/.yak-artifacts/shared/board.html', 'content' => 'x']]);

    expect(SharedFileWrites::nameFrom($line))->toBeNull();
});

it('ignores a file outside the shared folder', function (string $path) {
    expect(SharedFileWrites::nameFrom(toolResultLine(['type' => 'update', 'filePath' => $path])))->toBeNull();
})->with([
    '/workspace/src/board.html',
    '/workspace/.yak-artifacts/screenshots/board.png',
    '/workspace/.yak-artifacts/shared',
]);

it('ignores a file in a folder inside the shared folder', function () {
    expect(SharedFileWrites::nameFrom(toolResultLine(['type' => 'create', 'filePath' => '/workspace/.yak-artifacts/shared/sub/board.html'])))->toBeNull();
});

it('ignores a failed write', function () {
    expect(SharedFileWrites::nameFrom(toolResultLine('Error: file not found')))->toBeNull();
});

it('ignores a name that leaves the folder', function () {
    expect(SharedFileWrites::nameFrom(toolResultLine(['type' => 'create', 'filePath' => '/workspace/.yak-artifacts/shared/..'])))->toBeNull();
    expect(SharedFileWrites::nameFrom(toolResultLine(['type' => 'create', 'filePath' => '/workspace/.yak-artifacts/shared/../x.html'])))->toBeNull();
});

it('ignores a line that is not a user line', function () {
    $line = ['type' => 'assistant', 'tool_use_result' => ['filePath' => '/workspace/.yak-artifacts/shared/board.html']];

    expect(SharedFileWrites::nameFrom($line))->toBeNull();
});
