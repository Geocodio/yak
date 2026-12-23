<?php

use App\Services\PushWorkflows;

it('tells whether a workflow can start on a push to a branch without a pull request', function (string $trigger, bool $expected) {
    expect(PushWorkflows::runsOnPush("name: CI\n{$trigger}\njobs: {}\n", 'yak/export'))->toBe($expected);
})->with([
    'push without filters' => ['on: push', true],
    'push in a list' => ['on: [push, pull_request]', true],
    'pull requests only' => ['on: [pull_request, workflow_dispatch]', false],
    'push on the default branch' => ["on:\n  push:\n    branches: [main]\n  pull_request:", false],
    'push on a matching pattern' => ["on:\n  push:\n    branches: ['yak/*']", true],
    'push on every branch' => ["on:\n  push:\n    branches: ['**']", true],
    'a later exclusion' => ["on:\n  push:\n    branches: ['**', '!yak/**']", false],
    'an exclusion it cannot read' => ["on:\n  push:\n    branches: ['**', '!yak/[a-z]*']", true],
    'a pattern it cannot read' => ["on:\n  push:\n    branches: ['releases/v?']", true],
    'ignored branch' => ["on:\n  push:\n    branches-ignore: ['yak/**']", false],
    'ignored other branch' => ["on:\n  push:\n    branches-ignore: [main]", true],
    'tags only' => ["on:\n  push:\n    tags: ['v*']", false],
    'paths only' => ["on:\n  push:\n    paths: ['src/**']", true],
    'branch creation' => ['on: create', true],
    'an event it does not know' => ['on: [deployment]', true],
    'no triggers' => ['env: {}', true],
    'broken YAML' => ["on: [push\n  :", true],
]);
