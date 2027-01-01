<?php

use App\Models\Connection;
use App\Services\Automations\ConnectionToolKind;

it('counts a tool as reading only when it says so', function (array $tool, bool $isRead) {
    $connection = new Connection(['slug' => 'analytics', 'tools' => [['name' => 'read_report', ...$tool]]]);

    expect((new ConnectionToolKind)->isRead($connection, 'read_report'))->toBe($isRead)
        ->and((new ConnectionToolKind)->isRead($connection, 'another_tool'))->toBeFalse()
        ->and(ConnectionToolKind::writeName($connection, 'read_report'))->toBe('analytics.read_report');
})->with([
    'an annotation' => [['annotations' => ['readOnlyHint' => true]], true],
    'the flag isReadOnly' => [['isReadOnly' => true], true],
    'the flag readOnly' => [['readOnly' => true], true],
    'nothing' => [[], false],
    'an annotation that says no' => [['annotations' => ['readOnlyHint' => false], 'readOnly' => true], false],
    'a word instead of true' => [['readOnly' => 'yes'], false],
]);
