<?php

use App\Channels\Email\InputDriver;

const EMAIL_UNIT_NOTE = "Figure out why the error consumption is so high, and whether it's in the acme repo";

it('splits the note from the forwarded email for each client', function (string $client) {
    $email = (new InputDriver)->parsePayload(postmarkPayload(['TextBody' => forwardedEmailBody($client)]));

    expect($email->instruction)->toBe(EMAIL_UNIT_NOTE)
        ->and($email->forwardedContent)->toContain('consumed 82%')
        ->and($email->forwardedContent)->not->toContain(EMAIL_UNIT_NOTE)
        ->and($email->originalSender)->toBe('Sentry <noreply@md.getsentry.com>')
        ->and($email->originalDate)->not->toBeNull();
})->with(['gmail', 'apple-mail', 'hey', 'outlook', 'outlook-classic']);

it('reads an HTML-only forward', function () {
    $html = '<html><head><style>p{color:red}</style></head><body><div dir="ltr">' . e(EMAIL_UNIT_NOTE) . '<br><br><div class="gmail_quote">---------- Forwarded message ---------<br>From: Sentry &lt;noreply@md.getsentry.com&gt;<br>Date: Sun, Nov 9, 2026 at 8:31 PM<br>Subject: Budget<br><br><p>Your organization has consumed 82% of its budget.</p></div></div></body></html>';

    $email = (new InputDriver)->parsePayload(postmarkPayload(['TextBody' => '', 'HtmlBody' => $html]));

    expect($email->instruction)->toBe(EMAIL_UNIT_NOTE)
        ->and($email->forwardedContent)->toContain('consumed 82%')
        ->and($email->forwardedContent)->not->toContain('color:red');
});

it('splits an HTML-only Outlook forward', function () {
    $html = '<html><body><div>' . e(EMAIL_UNIT_NOTE) . '</div><div><br></div><hr style="display:inline-block;width:98%">'
        . '<div id="divRplyFwdMsg" dir="ltr"><font face="Calibri"><b>From:</b> Sentry &lt;noreply@md.getsentry.com&gt;<br><b>Sent:</b> Sunday, November 9, 2026 8:31 PM<br><b>To:</b> Alex Morgan<br><b>Subject:</b> Budget</font><div>&nbsp;</div></div>'
        . '<div><p>Your organization has consumed 82% of its budget.</p></div></body></html>';

    $email = (new InputDriver)->parsePayload(postmarkPayload(['TextBody' => '', 'HtmlBody' => $html]));

    expect($email->instruction)->toBe(EMAIL_UNIT_NOTE)
        ->and($email->forwardedContent)->toStartWith('From: Sentry <noreply@md.getsentry.com>')
        ->and($email->forwardedContent)->toContain('consumed 82%')
        ->and($email->originalDate)->toBe('Sunday, November 9, 2026 8:31 PM');
});

it('uses the whole text as instruction and content without a forward marker', function () {
    $text = "The geocoder returns 500s for PO boxes.\nCan you look?";
    $email = (new InputDriver)->parsePayload(postmarkPayload(['TextBody' => $text]));

    expect($email->instruction)->toBe($text)->and($email->forwardedContent)->toBe($text);
});

it('uses the default instruction when the note is empty', function () {
    $email = (new InputDriver)->parsePayload(postmarkPayload(['TextBody' => forwardedEmailBody('gmail', note: '')]));

    expect($email->instruction)->toBe('Look into the forwarded email below.');
});

it('reads sender, subject, recipients, the raw message and the thread ids', function () {
    $email = (new InputDriver)->parsePayload(postmarkPayload([
        'FromFull' => ['Email' => ' AMorgan@EXAMPLE.com '],
        'OriginalRecipient' => 'Yak@Yak.example.test',
        'ToFull' => [['Email' => 'a@b.c']],
        'CcFull' => [['Email' => 'C@D.e'], 'junk'],
        'BccFull' => 'nope',
    ], [
        'Message-ID' => '<reply-2@mail.gmail.com>',
        'In-Reply-To' => '<forward-1@example.com>',
        'References' => "<root@sentry.io>\n <forward-1@example.com>",
    ]));

    expect($email->fromEmail)->toBe('amorgan@example.com')
        ->and($email->subject)->toBe("Fwd: You've consumed 82% of your monthly pay-as-you-go budget for errors")
        ->and($email->recipients)->toBe(['yak@yak.example.test', 'a@b.c', 'c@d.e'])
        ->and($email->rawEmail)->toContain('DKIM-Signature:')
        ->and($email->autoSubmitted)->toBeFalse()
        ->and($email->messageId)->toBe('reply-2@mail.gmail.com')
        ->and($email->threadMessageIds)->toBe(['forward-1@example.com', 'root@sentry.io']);
});

it('detects auto-submitted and bulk mail', function (array $headers, bool $expected) {
    expect((new InputDriver)->parsePayload(postmarkPayload(headers: $headers))->autoSubmitted)->toBe($expected);
})->with([
    'auto-replied' => [['Auto-Submitted' => 'auto-replied'], true],
    'explicit no' => [['Auto-Submitted' => 'no'], false],
    'bulk' => [['Precedence' => 'bulk'], true],
    'list' => [['Precedence' => 'List'], true],
]);

it('keeps attachments with their base64 content and decoded size', function () {
    $content = base64_encode(str_repeat('x', 20));
    $email = (new InputDriver)->parsePayload(postmarkPayload(['Attachments' => [
        ['Name' => 'chart.png', 'Content' => $content, 'ContentType' => 'image/png', 'ContentLength' => 20, 'ContentID' => 'ii_1'],
        'not an attachment',
    ]]));

    expect($email->attachments)->toBe([
        ['name' => 'chart.png', 'contentType' => 'image/png', 'content' => $content, 'contentId' => 'ii_1', 'size' => 20],
    ]);
});

it('rejects a From that names more than one mailbox, however it is written', function (string $from, array $headers) {
    expect((new InputDriver)->parsePayload(postmarkPayload(['From' => $from], $headers)))->toBeNull();
})->with([
    'plain list' => ['amorgan@example.com, attacker@evil.test', []],
    'quoted local part' => ['amorgan@example.com, "x"@evil.test', []],
    'group syntax' => ['team: amorgan@example.com, x@evil.test;', []],
    'second address only in the raw header' => ['amorgan@example.com', ['From' => 'amorgan@example.com, "x"@evil.test']],
    'two raw From headers' => ['amorgan@example.com', ['From' => 'amorgan@example.com', 'from' => 'x@evil.test']],
    'quote inside a comment' => ['amorgan@example.com ("), x@evil.test, (")', []],
    'escaped quote inside a quoted string' => ['"a\\" b" amorgan@example.com, x@evil.test', []],
    'unbalanced quote' => ['"amorgan@example.com', []],
    'unbalanced comment' => ['amorgan@example.com (x', []],
    'no address at all' => ['Alex Morgan', []],
    'domain literal hiding a comma' => ['x@[1.2.3.4], amorgan@example.com', []],
    'bracket hiding a mailbox' => ['Team [, x@evil.test] amorgan@example.com', []],
    'address differs from the parsed sender' => ['attacker@evil.test', []],
    'display name that looks like the sender' => ['"amorgan@example.com" <attacker@evil.test>', []],
    'very long value' => [str_repeat('(', 5000) . 'amorgan@example.com' . str_repeat(')', 5000), []],
]);

it('accepts a single mailbox whose display name contains an @ or a comma', function (string $from) {
    expect((new InputDriver)->parsePayload(postmarkPayload(['From' => $from])))->not->toBeNull();
})->with([
    '"Morgan, Alex (amorgan@example.com)" <amorgan@example.com>',
    'Alex Morgan <amorgan@example.com> (work, laptop)',
]);

it('returns null for payloads without a usable sender', function (array $payload) {
    expect((new InputDriver)->parsePayload($payload))->toBeNull();
})->with([
    'empty' => [[]],
    'sender not an object' => [['FromFull' => 'x']],
    'blank sender' => [['FromFull' => ['Email' => ' ']]],
]);

it('survives malformed optional fields', function () {
    $email = (new InputDriver)->parsePayload(['FromFull' => ['Email' => 'a@b.c'], 'Headers' => 'nope', 'Attachments' => 'nope', 'TextBody' => ['x']]);

    expect($email->attachments)->toBe([])
        ->and($email->rawEmail)->toBe('')
        ->and($email->subject)->toBe('')
        ->and($email->instruction)->toBe('Look into the forwarded email below.');
});
