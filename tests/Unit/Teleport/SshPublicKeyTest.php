<?php

use App\Services\Ssh\InvalidSshKey;
use App\Services\Ssh\SshPublicKey;

/** Made with `ssh-keygen -t ed25519`; the fingerprint is what `ssh-keygen -lf` prints for it. */
const UNIT_ED25519_BLOB = 'AAAAC3NzaC1lZDI1NTE5AAAAICHevwcG+Ji2dddW6f0CAW6k7f6IiGA/2ZgAcwPUJmkR';
const UNIT_ED25519_FINGERPRINT = 'SHA256:BDEQRtV2P6QZjTZS9AEjfRzuEU9WQRmSIfIzebMcuQ0';
const UNIT_ECDSA_BLOB = 'AAAAE2VjZHNhLXNoYTItbmlzdHAyNTYAAAAIbmlzdHAyNTYAAABBBL+3UmGMn6Zp0zuAkQEjHZDzoFC3o0WR1yGhisTykZF5M3ZakTH8k57MXfpD9iFx0qFnuhv9rZNtfbDndCaznIQ=';

function unitSshString(string $value): string
{
    return pack('N', strlen($value)) . $value;
}

function unitRsaLine(int $topByte): string
{
    $modulus = "\0" . chr($topByte) . str_repeat("\x01", 255);

    return 'ssh-rsa ' . base64_encode(unitSshString('ssh-rsa') . unitSshString("\x01\x00\x01") . unitSshString($modulus));
}

function unitRejectionReason(string $input): string
{
    try {
        SshPublicKey::parse($input);
    } catch (InvalidSshKey $exception) {
        return $exception->reason;
    }

    return 'accepted';
}

it('accepts an ed25519 key, drops the comment and fingerprints it like ssh-keygen', function () {
    $parsed = SshPublicKey::parse('  ssh-ed25519 ' . UNIT_ED25519_BLOB . " tester@laptop\n");

    expect($parsed->type)->toBe('ssh-ed25519')
        ->and($parsed->line())->toBe('ssh-ed25519 ' . UNIT_ED25519_BLOB)
        ->and($parsed->fingerprint)->toBe(UNIT_ED25519_FINGERPRINT);
});

it('accepts an rsa key from 2048 bits', function () {
    expect(SshPublicKey::parse(unitRsaLine(0x80))->type)->toBe('ssh-rsa')
        ->and(unitRejectionReason(unitRsaLine(0x40)))->toBe('rsa_too_short');
});

it('wraps the key in authorized_keys options', function () {
    $line = 'ecdsa-sha2-nistp256 ' . UNIT_ECDSA_BLOB;

    expect(SshPublicKey::parse($line)->authorizedLine('restrict'))->toBe('restrict ' . $line);
});

it('rejects a private key without echoing it', function (string $input) {
    try {
        SshPublicKey::parse($input);
        $this->fail('Expected rejection.');
    } catch (InvalidSshKey $exception) {
        expect($exception->reason)->toBe('private_key')
            ->and($exception->getMessage())->toStartWith('That looks like a private key.')
            ->not->toContain('c2VjcmV0');
    }
})->with([
    'OpenSSH' => ['-----BEGIN OPENSSH ' . "PRIVATE KEY-----\nc2VjcmV0c2VjcmV0\n-----END OPENSSH PRIVATE KEY-----"],
    'PEM' => ['-----BEGIN RSA ' . "PRIVATE KEY-----\nc2VjcmV0\n-----END RSA PRIVATE KEY-----"],
    'PuTTY' => ["PuTTY-User-Key-File-3: ssh-ed25519\nc2VjcmV0"],
]);

it('rejects malformed input with its reason', function (string $input, string $reason) {
    expect(unitRejectionReason($input))->toBe($reason);
})->with([
    'options before the type' => ['command="x" ssh-ed25519 ' . UNIT_ED25519_BLOB, 'bad_format'],
    'two lines' => ['ssh-ed25519 ' . UNIT_ED25519_BLOB . "\nssh-ed25519 " . UNIT_ED25519_BLOB, 'multiple_lines'],
    'truncated base64' => ['ssh-ed25519 ' . substr(UNIT_ED25519_BLOB, 0, 20), 'bad_format'],
    'invalid base64' => ['ssh-ed25519 ***not base64***', 'bad_format'],
    'another type than the blob' => ['ecdsa-sha2-nistp256 ' . UNIT_ED25519_BLOB, 'bad_format'],
    'dsa' => ['ssh-dss ' . UNIT_ED25519_BLOB, 'unsupported_type'],
    'type only' => ['ssh-ed25519', 'bad_format'],
    'blank' => ['   ', 'bad_format'],
]);
