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
 * Waits for `$selector`, the sign that the app started, reloading the page when it does not appear. The test server
 * sometimes drops one asset of a page load; when that asset is a script the app never starts and the page stays
 * blank. With `$isReloadFirst` the helper reloads before it looks, for tests that reload on purpose.
 */
function reloadUntilPresent(mixed $page, string $selector, bool $isReloadFirst = true): mixed
{
    $quoted = json_encode($selector, JSON_THROW_ON_ERROR);

    for ($attempt = 1; $attempt <= 3; $attempt++) {
        if ($isReloadFirst || $attempt > 1) {
            $page->refresh();
        }
        $isStarted = $page->script("(async () => { for (let attempt = 0; attempt < 100 && !document.querySelector({$quoted}); attempt++) { await new Promise((resolve) => setTimeout(resolve, 50)); } return !!document.querySelector({$quoted}); })()");
        if ($isStarted) {
            return $page;
        }
    }

    expect(false)->toBeTrue('Expected [' . $selector . '] within three page loads.');

    return $page;
}
