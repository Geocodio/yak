<?php

it('waits for the state of a page, never for a time', function (): void {
    $files = [...glob(__DIR__ . '/../Browser/*Test.php') ?: [], ...glob(__DIR__ . '/../Pages/{,*/}*.ts', GLOB_BRACE) ?: []];
    $waits = [];

    foreach ($files as $file) {
        // It takes the pictures of the docs, and runs only by hand.
        if (basename($file) === 'DocsScreenshotsTest.php') {
            continue;
        }

        foreach (file($file) ?: [] as $index => $line) {
            if (preg_match('/->wait\(|->pressAndWaitFor\(|\bu?sleep\(|waitForTimeout\(/', $line) === 1) {
                $waits[] = basename($file) . ':' . ($index + 1);
            }
        }
    }

    expect($waits)->toBe([]);
});
