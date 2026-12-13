<?php

use Pest\Browser\Api\AwaitableWebpage;
use Pest\Browser\Execution;
use Pest\Browser\Playwright\Page;
use Pest\Browser\Support\GuessLocator;
use PHPUnit\Framework\ExpectationFailedException;

/*
 * The browser plugin gives every step one second and then does the whole step again, until it passes. For a check that is
 * right. An action that takes longer is done twice: a menu opens and closes again, a text or a file arrives twice.
 * Here an action first waits until its element is on the page and then runs once, with the full time. The steps inside
 * withinFrame() wait for themselves, so the frame as a whole is not repeated either.
 */
const BROWSER_ACTIONS = ['append', 'attach', 'click', 'drag', 'keys', 'press', 'pressAndWaitFor', 'rightClick', 'submit', 'typeSlowly', 'withinFrame', 'withKeyDown'];

/**
 * @param  array<int, mixed>  $arguments
 */
function waitForActionTarget(Page $page, string $action, array $arguments): void
{
    if (! in_array($action, BROWSER_ACTIONS, true) || in_array($action, ['submit', 'withKeyDown'], true)) {
        return;
    }

    Execution::instance()->waitForExpectation(function () use ($page, $action, $arguments): void {
        if ((new GuessLocator($page))->for($arguments[0])->count() === 0) {
            throw new ExpectationFailedException("Found no element [{$arguments[0]}] on the page for the step [{$action}].");
        }
    });
}

(function (): void {
    if (class_exists(AwaitableWebpage::class, false)) {
        return;
    }

    $source = (string) file_get_contents(__DIR__ . '/../../vendor/pestphp/pest-plugin-browser/src/Api/AwaitableWebpage.php');
    $patched = str_replace(
        ["'assertNoAccessibilityIssues',", "            ) {\n"],
        ["'assertNoAccessibilityIssues', ...\\BROWSER_ACTIONS,", "            ) {\n                \\waitForActionTarget(\$this->page, \$name, \$arguments);\n"],
        $source,
        $count,
    );

    if ($count !== 2) {
        throw new RuntimeException('AwaitableWebpage of the browser plugin has changed. Check tests/Helpers/BrowserActions.php.');
    }

    eval('?>' . $patched);
})();
