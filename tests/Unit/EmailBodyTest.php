<?php

use App\Channels\Email\InputDriver;
use App\Support\EmailBody;

function forwardedDescription(string $client = 'gmail', string $note = 'Please look into this.'): string
{
    $forward = (new InputDriver)::splitForward(forwardedEmailBody($client, $note))['forwarded'];

    return "{$note}\n\n---\n\n{$forward}";
}

it('puts the note first and the forwarded mail in a separate block', function (string $client) {
    $parts = EmailBody::split(forwardedDescription($client));

    expect($parts['note'])->toBe('Please look into this.')
        ->and($parts['forwarded']['from'])->toStartWith('Sentry')
        ->and($parts['forwarded']['date'])->not->toBeNull()
        ->and($parts['forwarded']['subject'])->toBe("You've consumed 82% of your monthly pay-as-you-go budget for errors")
        ->and($parts['forwarded']['body'])->toStartWith('Your organization, Acme')
        ->and($parts['forwarded']['body'])->not->toContain('Subject:');
})->with(['gmail', 'apple-mail', 'outlook', 'outlook-classic']);

it('has no forwarded block when the mail was not forwarded', function () {
    expect(EmailBody::split("Just a note\nwith two lines"))->toBe(['note' => "Just a note\nwith two lines", 'forwarded' => null]);
});

it('keeps line breaks and lists', function () {
    $html = EmailBody::html("Hi,\nsecond line\n\n• first\n• second\n- third\n\nBye");

    expect($html)->toContain("<p>Hi,<br>\nsecond line</p>")
        ->and($html)->toContain('<ul><li>first</li><li>second</li><li>third</li></ul>')
        ->and($html)->toContain('<p>Bye</p>');
});

it('escapes HTML in a mail', function () {
    $html = EmailBody::html('<script>alert(1)</script> & <b>bold</b>');

    expect($html)->not->toContain('<script>')->not->toContain('<b>')
        ->and($html)->toContain('&lt;script&gt;');
});

it('shows an image at its place and leaves the rest to the end', function () {
    $html = EmailBody::html("Before\n\n[Image #1]\n\nAfter [Image #7]", ['Image #1']);

    expect($html)->toContain('data-attachment-ref="Image #1"')
        ->and($html)->toContain('[Image #7]')->not->toContain('data-attachment-ref="Image #7"');
});

it('reads a mail with Windows line breaks, blank lines of spaces and a header that runs on', function () {
    $mail = "Note\r\n\r\n---\r\n\r\n---------- Forwarded message ---------\r\nFrom: Ann\r\nTo: a@example.com,\r\n b@example.com\r\nSent: Monday\r\n\r\nBody\r\n";

    expect(EmailBody::split($mail))->toBe(['note' => 'Note', 'forwarded' => ['from' => 'Ann', 'date' => 'Monday', 'subject' => null, 'body' => 'Body']])
        ->and(EmailBody::html("one\r\ntwo\r\n\r\n   \r\n\r\n- a\r\n   \r\n- b"))->toBe("<p>one<br>\ntwo</p>\n<ul><li>a</li><li>b</li></ul>");
});
