<?php

/**
 * Runs a script in the page that polls until `$ready` is true, then returns `$result`; the layout of a phone settles
 * a moment after a resize or a focus.
 */
function settled(mixed $page, string $ready, string $result): mixed
{
    return $page->script("(async () => { for (let attempt = 0; attempt < 80 && !({$ready}); attempt++) { await new Promise((resolve) => setTimeout(resolve, 50)); } return {$result}; })()");
}

/**
 * Waits until the selector is in the page (or, with `$isPresent` false, is gone). That is the signal that the part of
 * the page it belongs to has loaded and rendered; the point-in-time assertions (`assertPresent`, `assertVisible`) look
 * once and fail while a request the element depends on is still in flight or being retried.
 */
function waitUntilPresent(mixed $page, string $selector, bool $isPresent = true): void
{
    $quoted = json_encode($selector, JSON_THROW_ON_ERROR);
    $check = ($isPresent ? '' : '!') . "document.querySelector({$quoted})";

    $isSettled = $page->script("(async () => { for (let attempt = 0; attempt < 200 && !({$check}); attempt++) { await new Promise((resolve) => setTimeout(resolve, 50)); } return !!({$check}); })()");

    expect($isSettled)->toBeTrue('Expected [' . $selector . '] to ' . ($isPresent ? 'appear on' : 'leave') . ' the page within 10 seconds.');
}

/**
 * Clicks an element of a page that was just opened, after the element is there. The browser plugin gives every action
 * one second and repeats it after that, so a click that starts with the page load can land at the end of that second
 * and be sent twice: a toggle then opens and closes again.
 */
function clickWhenReady(mixed $page, string $selector): mixed
{
    waitUntilPresent($page, $selector);

    return $page->click($selector);
}

/**
 * Waits until the text is somewhere on the page: the signal for an update that arrives over a live connection, whose
 * timing a fixed wait can only guess at.
 */
function waitUntilSeen(mixed $page, string $text): void
{
    $quoted = json_encode($text, JSON_THROW_ON_ERROR);
    $check = "document.body.innerText.includes({$quoted})";

    $isSettled = $page->script("(async () => { for (let attempt = 0; attempt < 200 && !({$check}); attempt++) { await new Promise((resolve) => setTimeout(resolve, 50)); } return {$check}; })()");

    expect($isSettled)->toBeTrue('Expected the page to show [' . $text . '] within 10 seconds.');
}

/**
 * Waits until the element holds the text: for one place on the page that a live reload updates after another one did.
 */
function waitUntilSeenIn(mixed $page, string $selector, string $text): void
{
    $check = sprintf('(document.querySelector(%s)?.innerText ?? "").includes(%s)', json_encode($selector, JSON_THROW_ON_ERROR), json_encode($text, JSON_THROW_ON_ERROR));

    $isSettled = $page->script("(async () => { for (let attempt = 0; attempt < 200 && !({$check}); attempt++) { await new Promise((resolve) => setTimeout(resolve, 50)); } return {$check}; })()");

    expect($isSettled)->toBeTrue('Expected [' . $selector . '] to show [' . $text . '] within 10 seconds.');
}

/**
 * Waits until the page got no answer from the server for a second. A request that is still open when the test changes
 * the data is answered after that change, and brings it to the page.
 */
function waitUntilQuiet(mixed $page): void
{
    $page->script("(async () => { const lastAnswer = () => Math.max(0, ...performance.getEntriesByType('resource').map((entry) => entry.responseEnd)); for (let attempt = 0; attempt < 200 && performance.now() - lastAnswer() < 1000; attempt++) { await new Promise((resolve) => setTimeout(resolve, 50)); } })()");
}

/** Reloads the page, then waits until `$selector` is there. */
function reloadUntilPresent(mixed $page, string $selector): mixed
{
    $page->refresh();
    waitUntilPresent($page, $selector);

    return $page;
}
