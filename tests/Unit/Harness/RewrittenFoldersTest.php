<?php

it('names each new test once, and no old test', function (): void {
    $files = [
        'Feature/Ask/AskTest.php',
        'Feature/CoOwner/GateTest.php',
        'Feature/ExampleTest.php',
        'Feature/NewTest.php',
        'Feature/Threads/LogTest.php',
        'Feature/Threads/NewTest.php',
        'Feature/Threads/Log/AppendTest.php',
        'Feature/Threads/Log/Deep/TrimTest.php',
        'Feature/Threads/New/AddedTest.php',
        'Feature/Threads/New/Deep/MoreTest.php',
        'Feature/Api/App/Tasks/ShowTest.php',
        'Feature/Api/App/New/ShowTest.php',
    ];

    expect(chooseRewritten($files, [
        'Feature/Ask',
        'Feature/ExampleTest.php',
        'Feature/Threads/LogTest.php',
        'Feature/Threads/Log',
        'Feature/Api/App/Tasks',
    ]))->toBe([
        'Feature/CoOwner',
        'Feature/NewTest.php',
        'Feature/Threads/NewTest.php',
        'Feature/Threads/New',
        'Feature/Api/App/New',
    ]);
});
