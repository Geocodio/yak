<?php

use App\Services\Sandboxes\TemplateCopies;

test('a copy is named after its template, repository and version', function (): void {
    expect(TemplateCopies::containerName('yak-tpl-app', '12'))->toBe('yak-tpl-app-v12')
        ->and(TemplateCopies::containerName('yak-base', '15-0123456789ab'))->toBe('yak-base-v15-0123456789ab')
        ->and(TemplateCopies::containerName('yak-tpl-app', '12', 7))->toBe('yak-tpl-app-r7-v12')
        ->and(TemplateCopies::containerName(str_repeat('a', 60), '1'))->toBe(str_repeat('a', 60) . '-v1');
});

test('a long name is cut to 63 characters, keeps the repository id and stays apart from its neighbour', function (): void {
    $start = 'yak-tpl-' . str_repeat('a', 60);
    $first = TemplateCopies::containerName("{$start}-one", '12', 345);

    expect($first)->toHaveLength(63)
        ->toStartWith('yak-tpl-aaaa')
        ->toEndWith('-' . substr(sha1("{$start}-one-r345-v12"), 0, 8) . '-r345-v12')
        ->and(TemplateCopies::containerName("{$start}-two", '12', 345))->not->toBe($first)
        ->and(TemplateCopies::isCopyName($first))->toBeTrue();
});

test('only the names that a copy gets count as copy names', function (string $name, bool $isCopy): void {
    expect(TemplateCopies::isCopyName($name))->toBe($isCopy);
})->with([
    ['yak-tpl-gone-r99-v1', true],
    ['yak-base-v3', true],
    ['yak-base-v3-0123456789ab', true],
    ['yak-tpl-' . str_repeat('a', 49) . '-r1-v1', true],
    ['yak-tpl-' . str_repeat('a', 50) . '-r1-v1', false],
    ['yak-base', false],
    ['yak-base-v3-copy', false],
    ['my-yak-base-v3', false],
    ['yak-tpl-app', false],
    ['yak-tpl-app-v2', false],
    ['yak-tpl-app-r1-v2-old', false],
    ['yak-tpl-app-r1-v2;reboot', false],
    ["yak-tpl-app-r1-v2\n", false],
    ['yak-thread-4', false],
    ['task-9', false],
]);
