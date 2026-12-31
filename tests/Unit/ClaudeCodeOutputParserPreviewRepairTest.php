<?php

use App\Agents\ClaudeCodeOutputParser;
use App\Enums\PreviewRepairVerdict;

it('parses a recipe verdict', function () {
    $text = "I fixed the recipe.\n\n```preview_repair\n{\"verdict\": \"recipe\", \"cause\": \"The Dockerfile was removed.\", \"introduced_by\": \"d6dd223\"}\n```";

    expect(ClaudeCodeOutputParser::extractPreviewRepairVerdict($text))->toBe([
        'verdict' => PreviewRepairVerdict::Recipe,
        'cause' => 'The Dockerfile was removed.',
        'introduced_by' => 'd6dd223',
    ]);
});

it('treats a verdict it cannot read as unknown', function (string $text) {
    expect(ClaudeCodeOutputParser::extractPreviewRepairVerdict($text))->toBe([
        'verdict' => PreviewRepairVerdict::Unknown,
        'cause' => '',
        'introduced_by' => null,
    ]);
})->with([
    'no block' => ['No block here.'],
    'pending verdict' => ["```preview_repair\n{\"verdict\": \"pending\", \"cause\": \"x\"}\n```"],
    'unknown value' => ["```preview_repair\n{\"verdict\": \"nonsense\", \"cause\": \"x\"}\n```"],
    'bad json' => ["```preview_repair\n{verdict: recipe\n```"],
]);

it('trims the cause and drops an empty commit', function () {
    $text = "```preview_repair\n{\"verdict\": \"recipe\", \"cause\": \" Gone. \", \"introduced_by\": \"\"}\n```";

    expect(ClaudeCodeOutputParser::extractPreviewRepairVerdict($text))->toBe(['verdict' => PreviewRepairVerdict::Recipe, 'cause' => 'Gone.', 'introduced_by' => null]);
});
