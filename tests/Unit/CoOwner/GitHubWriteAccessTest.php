<?php

use App\Services\CoOwner\GitHubWriteAccess;

it('grants write by role name or push permission, and nothing less', function (?array $permission, bool $grantsWrite): void {
    expect(GitHubWriteAccess::grantsWrite($permission))->toBe($grantsWrite);
})->with([
    'admin' => [['role_name' => 'admin'], true],
    'maintain' => [['role_name' => 'maintain'], true],
    'write' => [['role_name' => 'write'], true],
    'triage' => [['role_name' => 'triage'], false],
    'read' => [['role_name' => 'read'], false],
    'a custom role that may push' => [['role_name' => 'deployer', 'user' => ['permissions' => ['push' => true]]], true],
    'a custom role that may not push' => [['role_name' => 'deployer', 'user' => ['permissions' => ['push' => false]]], false],
    'not a collaborator' => [null, false],
]);
