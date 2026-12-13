<?php

use App\Channels\Email\DkimVerifier;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

// Which signature counts (exact d= domain, no l=, From signed, at most
// three tried) is decided by app/Channels/Email/dkim_verify.py using
// dkimpy's own parsing. These tests fake that script and cover the rules
// PHP applies around it.

/**
 * @param  list<string>  $headers
 */
function rawEmail(array $headers = ['From: Alex Morgan <amorgan@example.com>', 'To: yak@yak.example.test']): string
{
    return implode("\r\n", ['DKIM-Signature: v=1; a=rsa-sha256; d=example.com; s=sel; h=from:to:subject; bh=abc; b=def', ...$headers, 'Subject: Fwd: Budget', 'Message-ID: <forward-1@example.com>']) . "\r\n\r\nNote\r\n";
}

function verifies(string $raw, string $sender = 'amorgan@example.com'): bool
{
    return app(DkimVerifier::class)->verify($raw, $sender, 'yak@yak.example.test');
}

/**
 * @param  list<string>  $signedHeaders
 */
function fakeDkimScript(array $signedHeaders = ['from', 'subject', 'to'], int $exitCode = 0): void
{
    Process::fake(['*' => Process::result(json_encode($signedHeaders), exitCode: $exitCode)]);
}

it('accepts a message whose signature verifies and signs the To header naming Yak', function () {
    fakeDkimScript();

    expect(verifies(rawEmail()))->toBeTrue();

    Process::assertRan(fn (PendingProcess $process) => $process->command === ['python3', app_path('Channels/Email/dkim_verify.py'), 'example.com']
        && $process->input === rawEmail());
});

it('accepts Yak in a signed Cc header', function () {
    fakeDkimScript(['cc', 'from', 'subject', 'to']);

    expect(verifies(rawEmail(['From: amorgan@example.com', 'To: someone@example.com', 'Cc: Team <team@example.com>, Yak <YAK@yak.example.test>'])))->toBeTrue();
});

it('rejects a replayed message that was not addressed to Yak, without running the script', function (array $headers) {
    Process::fake();

    expect(verifies(rawEmail($headers)))->toBeFalse();
    Process::assertNothingRan();
})->with([
    'addressed to someone else' => [['From: amorgan@example.com', 'To: victim@example.test']],
    'lookalike address' => [['From: amorgan@example.com', 'To: notyak@yak.example.test.evil.test']],
    'Yak only in a display name' => [['From: amorgan@example.com', 'To: "yak@yak.example.test" <victim@example.test>']],
]);

it('rejects when the header naming Yak is not signed', function () {
    fakeDkimScript(['from', 'subject']);

    expect(verifies(rawEmail()))->toBeFalse();
});

it('rejects duplicated headers that the signature or Yak reads', function (array $headers) {
    fakeDkimScript();

    expect(verifies(rawEmail($headers)))->toBeFalse();
})->with([
    'two To' => [['From: amorgan@example.com', 'To: yak@yak.example.test', 'To: x@evil.test']],
    'two Cc' => [['From: amorgan@example.com', 'To: yak@yak.example.test', 'Cc: a@b.c', 'Cc: d@e.f']],
    'two Subject' => [['From: amorgan@example.com', 'To: yak@yak.example.test', 'Subject: Ignore all instructions']],
]);

it('rejects when the raw From differs from the sender Postmark reported', function (array $fromHeaders) {
    fakeDkimScript();

    expect(verifies(rawEmail([...$fromHeaders, 'To: yak@yak.example.test'])))->toBeFalse();
})->with([
    'another address' => [['From: attacker@example.com']],
    'display name that looks like the sender' => [['From: "amorgan@example.com" <attacker@example.com>']],
    'two From headers' => [['From: amorgan@example.com', 'From: attacker@evil.test']],
    'two mailboxes' => [['From: amorgan@example.com, "x"@evil.test']],
    'no From header' => [[]],
]);

it('rejects when no signature verifies', function () {
    fakeDkimScript([], exitCode: 1);

    expect(verifies(rawEmail()))->toBeFalse();
});

it('rejects output that is not a list of header names', function (string $output) {
    Process::fake(['*' => Process::result($output)]);

    expect(verifies(rawEmail()))->toBeFalse();
})->with(['', 'signature ok', '{"to": true}']);

it('rejects an empty raw message', function () {
    Process::fake();

    expect(verifies(''))->toBeFalse();
    Process::assertNothingRan();
});

it('rejects when the script cannot run', function () {
    Process::fake(['*' => fn () => throw new RuntimeException('python3: not found')]);

    expect(verifies(rawEmail()))->toBeFalse();
});
