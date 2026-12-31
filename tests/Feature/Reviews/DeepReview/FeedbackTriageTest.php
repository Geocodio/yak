<?php

use App\Ai\Agents\ReviewFeedbackTriage;
use App\Services\ReviewFeedbackTriageDecision;
use Laravel\Ai\Prompts\AgentPrompt;

it('acts unless the agent cleanly says there is nothing to change', function () {
    $answers = ['none' => 'none', "  NONE\n" => 'none', 'answer' => 'answer', 'act' => 'act', 'I think nothing needs doing here.' => 'act'];

    foreach ($answers as $answer => $decision) {
        ReviewFeedbackTriage::fake([$answer]);

        expect(app(ReviewFeedbackTriageDecision::class)->decide('Add CSV export', '> LGTM'))->toBe($decision);
    }
    ReviewFeedbackTriage::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->contains('Add CSV export') && $prompt->contains('> LGTM'));

    ReviewFeedbackTriage::fake(function () {
        throw new RuntimeException('provider down');
    });

    expect(app(ReviewFeedbackTriageDecision::class)->decide('x', 'y'))->toBe('act');
});
