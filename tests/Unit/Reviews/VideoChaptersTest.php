<?php

use App\DataTransferObjects\WalkthroughTimeline;
use App\Services\Mp4ChapterWriter;

it('builds an ffmetadata document with contiguous, escaped chapters', function (): void {
    $timeline = new WalkthroughTimeline(30, 1440, 952, 80.0, 2400, [], [
        ['title' => 'Geography levels', 'startSeconds' => 4.0, 'shots' => []],
        ['title' => "Published; a=b #1 \\ two\nlines", 'startSeconds' => 31.0005, 'shots' => []],
    ], []);

    expect((new Mp4ChapterWriter)->ffmeta($timeline))->toBe(
        ";FFMETADATA1\n"
        . "[CHAPTER]\nTIMEBASE=1/1000\nSTART=4000\nEND=31001\ntitle=Geography levels\n"
        . "[CHAPTER]\nTIMEBASE=1/1000\nSTART=31001\nEND=80000\ntitle=Published\\; a\\=b \\#1 \\\\ two lines\n",
    );
});
