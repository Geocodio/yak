<?php

use App\DataTransferObjects\DeepReviewRequest;

it('reads the answer and its reason from the deep review section', function (string $output, bool $requested, string $reason) {
    $request = DeepReviewRequest::fromAgentOutput($output);

    expect([$request->requested, $request->reason])->toBe([$requested, $reason]);
})->with([
    'a yes between other sections' => ["## Summary\nFine.\n\n## Deep review\n\nyes\n\nMoney logic with retries.\n\n## Verdict\nApprove", true, 'Money logic with retries.'],
    'a bold yes under a heading in other case' => ["## deep REVIEW\n**Yes**\nTouches the queue worker.", true, 'Touches the queue worker.'],
    'a no' => ["## Deep review\nno\nSmall rename.", false, 'Small rename.'],
    'no section' => ["## Summary\nFine.", false, ''],
    'an unreadable answer' => ["## Deep review\nmaybe, hard to say\nSomething.", false, ''],
    'the next heading right after' => ["## Deep review\nyes\n\n## Verdict\nApprove", true, ''],
    'a yes that ends the output' => ["## Summary\nFine.\n\n## Deep review\nyes", true, ''],
]);

it('turns a hostile reason into one short line of inert text', function () {
    $request = DeepReviewRequest::fromAgentOutput("## Deep review\nyes\n@org/team <details> <img src=x> `code` &#64;bob " . str_repeat('long ', 80));

    expect($request->reason)->not->toContain('@org')->not->toContain('<details')->not->toContain('<img')->not->toContain('`')
        ->not->toContain('&#64;')->not->toContain("\n")
        ->and(mb_strlen($request->reason))->toBe(200)
        ->and($request->reason)->toStartWith("@\u{200B}org/team <\u{200B}details> <\u{200B}img");
});
