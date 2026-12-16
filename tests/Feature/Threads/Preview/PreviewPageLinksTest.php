<?php

use App\Models\Thread;
use App\Models\YakTask;
use App\Support\Markdown;
use App\YakPromptBuilder;

it('tells Claude to link preview pages with the preview scheme', function () {
    $thread = Thread::factory()->create();
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);

    expect(YakPromptBuilder::threadSystemPrompt($task, $thread))->toContain('PREVIEW PAGES')->toContain('(preview:/pricing)');
});

it('keeps a preview link in rendered Markdown so the page can show it as a card', function () {
    expect(Markdown::toHtml('Check [/pricing.md](preview:/pricing.md) first.'))->toContain('<a href="preview:/pricing.md">/pricing.md</a>');
});
