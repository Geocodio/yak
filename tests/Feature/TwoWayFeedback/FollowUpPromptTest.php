<?php

use App\YakPromptBuilder;

test('followUpPrompt embeds the instructions and frames the PR as already open', function () {
    $prompt = YakPromptBuilder::followUpPrompt('Handle the empty-state when there are no rows');

    expect($prompt)->toContain('Handle the empty-state when there are no rows')
        ->and($prompt)->toContain('already open')
        ->and($prompt)->toContain('same branch');
});

test('followUpPrompt tells the agent to summarize only the follow-up changes', function () {
    $prompt = YakPromptBuilder::followUpPrompt('Handle the empty-state when there are no rows');

    expect($prompt)->toContain('only what you changed in response to this feedback')
        ->and($prompt)->toContain('Do not restate the original PR description');
});

test('followUpPrompt asks for the two-section summary', function () {
    $prompt = YakPromptBuilder::followUpPrompt('Handle the empty-state');

    expect($prompt)->toContain('## What changed in this run')
        ->and($prompt)->toContain('## PR description')
        ->and($prompt)->toContain('`Unchanged.`')
        ->and($prompt)->toContain('Rewrite; do not append a changelog');
});

test('followUpPrompt asks for a new recording only when something reviewable changed', function () {
    $prompt = YakPromptBuilder::followUpPrompt('Handle the empty-state');

    expect($prompt)->toContain('call `request_walkthrough` after you commit')
        ->and($prompt)->toContain('If nothing of that changed, call nothing');
});

test('followUpPrompt tells the agent to answer questions without changing code', function () {
    $prompt = YakPromptBuilder::followUpPrompt('Why a queue here?');

    expect($prompt)->toContain('question or a disagreement')
        ->and($prompt)->toContain('do not change code for them');
});

test('followUpPrompt asks for one tagged reply per inline comment', function () {
    $prompt = YakPromptBuilder::followUpPrompt('- [c:12345] app/Foo.php:7 — why a queue here?');

    expect($prompt)->toContain('## Replies')
        ->and($prompt)->toContain('- [c:<id>]')
        ->and($prompt)->toContain('one entry for every tagged comment')
        ->and($prompt)->toContain('question or a disagreement')
        ->and($prompt)->toContain('do not change code for them');
});
