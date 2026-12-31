<?php

use App\Channels\Linear\IssueImages;

const LINEARCHANNEL_UNIT_UPLOAD = 'https://uploads.linear.app/workspace/org/image-one';

function linearchannelNode(string $source, string $alt): string
{
    return '<linear-image>' . json_encode(['type' => 'image', 'attrs' => ['src' => $source, 'alt' => $alt]]) . '</linear-image>';
}

it('turns both Linear image formats into labels, one label for each image', function () {
    $text = 'One ' . linearchannelNode(LINEARCHANNEL_UNIT_UPLOAD . '?signature=abc', 'junk-inbox.png')
        . ' two ![second.png](https://uploads.linear.app/workspace/org/image-two) again ![](' . LINEARCHANNEL_UNIT_UPLOAD . ')';

    expect((new IssueImages)->extract($text))->toBe([
        'text' => 'One [Image #1] two [Image #2] again [Image #1]',
        'images' => [
            ['reference' => 'Image #1', 'url' => LINEARCHANNEL_UNIT_UPLOAD, 'name' => 'junk-inbox.png'],
            ['reference' => 'Image #2', 'url' => 'https://uploads.linear.app/workspace/org/image-two', 'name' => 'second.png'],
        ],
    ]);
});

it('never treats another host or plain HTTP as a Linear upload', function (string $source) {
    $parsed = (new IssueImages)->extract(linearchannelNode($source, 'Chart') . ' ![Logo](https://example.com/logo.png)');

    expect($parsed)->toBe(['text' => "[Chart]({$source}) ![Logo](https://example.com/logo.png)", 'images' => []]);
})->with(['https://uploads.linear.app.evil.test/steal', 'http://uploads.linear.app/workspace/org/image-one']);

it('keeps the text readable when an image node is malformed', function () {
    expect((new IssueImages)->extract('Before <linear-image>{not json</linear-image> after')['text'])->toBe('Before  after');
});
