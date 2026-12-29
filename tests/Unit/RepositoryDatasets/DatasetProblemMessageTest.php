<?php

use App\Exceptions\DatasetCommandFailed;
use App\Mail\DatasetProblemMail;

it('builds the warning mail with the pause first and the last output line only when there is one', function (string $lastLine, string $pause, string $start, array $sections) {
    $mail = new DatasetProblemMail('acme/app', $lastLine, 'acme-app', $pause);

    expect((fn (): array => $this->notice())->call($mail))->toBe([
        'tone' => 'warn',
        'badge' => 'Data problem',
        'title' => 'The data of acme/app does not download',
        'sentence' => $start . 'Sandboxes keep the data they have. Retry on the server with: php artisan yak:dataset-fetch acme-app',
        'buttons' => [],
        'sections' => $sections,
        'footer' => 'You get this because you are an admin of this Yak.',
    ])->and($mail->envelope()->subject)->toBe('The data of acme/app does not download');
})->with([
    'an output line' => ['403', '', '', ['Last line of output' => '403']],
    'a pause' => ['', 'Disk full.', 'Disk full. ', []],
]);

it('keeps the exit code and the first 500 characters of the error of a failed command', function () {
    $failure = DatasetCommandFailed::for('clone', 7, "\n " . str_repeat('x', 501));

    expect($failure->getMessage())->toBe('Dataset clone failed (exit 7): ' . str_repeat('x', 500))
        ->and($failure->getCode())->toBe(7);
});
