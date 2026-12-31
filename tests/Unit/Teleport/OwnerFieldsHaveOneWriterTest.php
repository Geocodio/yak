<?php

it('is the only code that writes the owner fields of an existing thread', function () {
    $allowed = [
        'app/Services/Teleport/OwnershipMover.php',
        // Sets the first owner when the thread is created by a teleport up.
        'app/Services/Teleport/TeleportThreadCreator.php',
        // Reads the fields into the API body.
        'app/Services/Teleport/ThreadApiPayload.php',
    ];
    $root = dirname(__DIR__, 3);
    $offenders = [];

    foreach (['app/Services/Teleport', 'app/Http', 'app/Jobs', 'app/Listeners'] as $directory) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/{$directory}")) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace("{$root}/", '', $file->getPathname());

            if (in_array($relative, $allowed, true)) {
                continue;
            }

            if (preg_match("/['\"]owner_(side|device_id)['\"]\\s*=>|->owner_(side|device_id)\\s*=[^=]/", (string) file_get_contents($file->getPathname())) === 1) {
                $offenders[] = $relative;
            }
        }
    }

    expect($offenders)->toBe([]);
});
