<?php

use App\Http\Requests\Concerns\AcknowledgesPrivatePublish;
use App\Services\Threads\ClearCommand;
use App\Support\AttachmentReferences;
use Illuminate\Foundation\Http\FormRequest;

it('takes only a message that is exactly /clear as the clear command', function (): void {
    foreach (['/clear' => true, "  /clear\n" => true, '/clear please' => false, 'please /clear' => false, '/Clear' => false, '' => false] as $text => $expected) {
        expect(ClearCommand::matches((string) $text))->toBe($expected, (string) $text);
    }
});

it('strips attachment tokens and tidies the whitespace', function (): void {
    $cases = [
        'Fix this tooltip [Image #1]' => 'Fix this tooltip',
        'Fix [Image #1] this  [File #2] tooltip' => 'Fix this tooltip',
        'No tokens [here]' => 'No tokens [here]',
    ];

    foreach ($cases as $text => $expected) {
        expect(AttachmentReferences::stripFromText($text))->toBe($expected, $text);
    }
});

it('reads the acknowledgement of a private publish as a boolean input', function (): void {
    $request = new class extends FormRequest
    {
        use AcknowledgesPrivatePublish;
    };

    expect((new $request)->acknowledgedPrivatePublish())->toBeFalse()
        ->and($request->merge(['acknowledged_private_publish' => 'true'])->acknowledgedPrivatePublish())->toBeTrue();
});
