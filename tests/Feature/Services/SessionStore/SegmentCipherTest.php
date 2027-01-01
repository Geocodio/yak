<?php

use App\Services\SessionStore\SegmentCipher;

beforeEach(function (): void {
    config(['yak.threads.session_store_key' => base64_encode(sodium_crypto_secretbox_keygen())]);
});

it('round trips bytes under a fresh nonce each time', function (string $plaintext): void {
    $cipher = new SegmentCipher;
    $blob = $cipher->encrypt($plaintext);

    expect($cipher->decrypt($blob))->toBe($plaintext)
        ->and($cipher->encrypt($plaintext))->not->toBe($blob);
})->with(['', "line\n", "\x00\xff\xfe binary"]);

it('rejects a blob that is tampered with, cut short or sealed with another key', function (Closure $damage): void {
    $cipher = new SegmentCipher;
    $blob = $damage($cipher->encrypt('secret'));

    expect(fn () => $cipher->decrypt($blob))->toThrow(RuntimeException::class);
})->with([
    'tampered' => [fn (string $blob): string => substr($blob, 0, -1) . ($blob[-1] ^ "\x01")],
    'too short' => [fn (string $blob): string => 'short'],
    'another key' => [function (string $blob): string {
        config(['yak.threads.session_store_key' => base64_encode(sodium_crypto_secretbox_keygen())]);

        return $blob;
    }],
]);

it('refuses to run without a valid key', function (?string $key): void {
    config(['yak.threads.session_store_key' => $key]);

    expect(fn () => (new SegmentCipher)->encrypt('x'))->toThrow(RuntimeException::class, 'YAK_SESSION_STORE_KEY');
})->with([
    'none' => [null],
    'empty' => [''],
    'too short' => [base64_encode(str_repeat('k', 16))],
    'not base64' => ['!!!!' . base64_encode(str_repeat('k', 32))],
]);
