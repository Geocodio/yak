<?php

use App\DataTransferObjects\ParsedPriorFinding;

it('builds from a structurer array with each known status', function (string $status) {
    $finding = ParsedPriorFinding::fromArray(['id' => '42', 'status' => $status, 'reply_body' => 'Fixed in c0ffee1.']);

    expect([$finding->commentId, $finding->status, $finding->replyBody])->toBe([42, $status, 'Fixed in c0ffee1.']);
})->with(['fixed', 'still_outstanding', 'untouched', 'withdrawn']);

it('treats missing reply_body as empty string', function () {
    expect(ParsedPriorFinding::fromArray(['id' => 42, 'status' => 'untouched'])->replyBody)->toBe('');
});

it('throws on a missing key or an unknown status', function (array $raw, string $message) {
    expect(fn () => ParsedPriorFinding::fromArray($raw))->toThrow(RuntimeException::class, $message);
})->with([
    'no id' => [['status' => 'fixed'], 'Prior finding missing required key: id'],
    'no status' => [['id' => 1], 'Prior finding missing required key: status'],
    'unknown status' => [['id' => 1, 'status' => 'maybe', 'reply_body' => ''], "Invalid prior-finding status 'maybe'"],
]);
