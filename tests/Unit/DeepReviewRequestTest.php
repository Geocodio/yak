<?php

use App\DataTransferObjects\DeepReviewRequest;

it('reads a yes with its reason', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Summary\nFine.\n\n## Deep review\n\nyes\n\nMoney logic with retries.\n\n## Verdict\nApprove");

    expect($request->requested)->toBeTrue()->and($request->reason)->toBe('Money logic with retries.');
});

it('reads a bold yes and a case-insensitive heading', function () {
    $request = DeepReviewRequest::fromAgentOutput("## deep REVIEW\n**Yes**\nTouches the queue worker.");

    expect($request->requested)->toBeTrue()->and($request->reason)->toBe('Touches the queue worker.');
});

it('reads a no', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Deep review\nno\nSmall rename.");

    expect($request->requested)->toBeFalse()->and($request->reason)->toBe('Small rename.');
});

it('treats a missing section as no request', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Summary\nFine.");

    expect($request->requested)->toBeFalse()->and($request->reason)->toBe('');
});

it('treats an unreadable section as no request', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Deep review\nmaybe, hard to say\nSomething.");

    expect($request->requested)->toBeFalse()->and($request->reason)->toBe('');
});

it('does not read the next heading as the reason', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Deep review\nyes\n\n## Verdict\nApprove");

    expect($request->requested)->toBeTrue()->and($request->reason)->toBe('');
});

it('turns a hostile reason into one short line of inert text', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Deep review\nyes\n@org/team <details> <img src=x> `code` &#64;bob " . str_repeat('long ', 80));

    expect($request->reason)->not->toContain('@org')->not->toContain('<details')->not->toContain('<img')->not->toContain('`')
        ->not->toContain('&#64;')->not->toContain("\n")
        ->and(mb_strlen($request->reason))->toBeLessThanOrEqual(200)
        ->and($request->reason)->toStartWith("@\u{200B}org/team <\u{200B}details> <\u{200B}img");
});

it('reads a bare yes at the end of the output as a request with no reason', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Summary\nFine.\n\n## Deep review\nyes");

    expect($request->requested)->toBeTrue()->and($request->reason)->toBe('');
});
