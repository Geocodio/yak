<?php

use App\Enums\TaskMode;
use App\Http\Resources\ThreadMilestonesData;
use App\Http\Resources\ThreadResearchReportData;
use App\Models\Artifact;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadEvent;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    Storage::fake('artifacts');
    Cache::flush();
    $this->withoutVite();
    $this->thread = Thread::factory()->create();
});

function reportHtml(string $title = 'Which HTTP client retries idempotent requests', string $figures = '<dl class="figures"><div><dt>Clients</dt><dd>7<small>of 9 checked</small></dd></div><div><dt>Retry by default</dt><dd>3</dd></div><div><dt>Opt in</dt><dd>4</dd></div><div><dt>Extra</dt><dd>1</dd></div></dl>'): string
{
    return <<<HTML
    <!doctype html><html><head><title>TITLE</title></head><body><article class="page">
    <header><div class="eyebrow">Yak research</div><h1>{$title}</h1>
    <div class="byline"><span>2026-12-03</span><span>acme/app</span><span>6 min read</span></div></header>
    <div class="bottom-line"><span class="label">Bottom line</span><p>Three of the seven clients retry safe methods on their own; the rest need a retry policy.</p></div>
    {$figures}
    </article></body></html>
    HTML;
}

function researchReport(Thread $thread, string $html, array $taskAttributes = [], string $filename = 'research.html'): array
{
    $task = YakTask::factory()->success()->create(['thread_id' => $thread->id, 'mode' => TaskMode::Research, ...$taskAttributes]);
    Storage::disk('artifacts')->put("{$task->id}/{$filename}", $html);
    $artifact = Artifact::create(['yak_task_id' => $task->id, 'type' => 'research', 'role' => null, 'filename' => $filename, 'disk_path' => "{$task->id}/{$filename}", 'size_bytes' => strlen($html)]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'commits' => 0]);
    $sequence = (int) ThreadEvent::query()->where('thread_id', $thread->id)->max('sequence') + 1;
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence, 'type' => 'turn', 'payload' => ['turnId' => $run->id, 'state' => 'running']]);
    ThreadEvent::factory()->create(['thread_id' => $thread->id, 'sequence' => $sequence + 1]);

    return [$task, $artifact, $run, $sequence + 1];
}

function researchReportFor(Thread $thread): ?array
{
    return ThreadResearchReportData::for($thread, ThreadMilestonesData::for($thread));
}

it('reads the card from the house template', function () {
    [$task, , $run, $lastSequence] = researchReport($this->thread, reportHtml());

    $report = researchReportFor($this->thread);

    expect($report)->toMatchArray([
        'title' => 'Which HTTP client retries idempotent requests',
        'summary' => 'Three of the seven clients retry safe methods on their own; the rest need a retry policy.',
        'readingTime' => '6 min read',
        'figures' => [['label' => 'Clients', 'value' => '7'], ['label' => 'Retry by default', 'value' => '3'], ['label' => 'Opt in', 'value' => '4']],
        'runId' => (string) $run->id,
        'afterSequence' => $lastSequence,
    ])->and($report['url'])->toBe(route('artifacts.viewer', ['task' => $task, 'filename' => 'research.html']))
        ->and($report['writtenAt'])->toBeString();
});

it('trims a long summary on a word boundary', function () {
    $words = implode(' ', array_fill(0, 80, 'retries'));
    researchReport($this->thread, str_replace('Three of the seven clients retry safe methods on their own; the rest need a retry policy.', $words, reportHtml()));

    $summary = researchReportFor($this->thread)['summary'];

    expect(strlen($summary))->toBeLessThanOrEqual(243)->and($summary)->toEndWith('retries...');
});

it('leaves out the pieces a report lacks', function () {
    researchReport($this->thread, reportHtml(figures: ''));

    expect(researchReportFor($this->thread))->toMatchArray(['figures' => [], 'readingTime' => '6 min read']);
});

it('falls back to the task title when the page is not a report', function () {
    researchReport($this->thread, '<<div><p>unclosed', ['title' => 'Compare retry behaviour']);

    expect(researchReportFor($this->thread))->toMatchArray(['title' => 'Compare retry behaviour', 'summary' => null, 'readingTime' => null, 'figures' => []]);
});

it('shows the newest report of the thread and keeps the earlier ones', function () {
    [$first, , , $firstSequence] = researchReport($this->thread, reportHtml('First report'));
    [$second] = researchReport($this->thread, reportHtml('Revised report'), ['parent_task_id' => null]);

    $report = researchReportFor($this->thread);

    expect($report['title'])->toBe('Revised report')->and($report['url'])->toContain($second->public_id)
        ->and($report['earlier'])->toHaveCount(1)
        ->and($report['earlier'][0])->toMatchArray(['title' => 'First report', 'afterSequence' => $firstSequence])
        ->and($report['earlier'][0]['url'])->toContain($first->public_id);
});

it('keeps the report where it was when a follow-up only read it', function () {
    [$first, , , $firstSequence] = researchReport($this->thread, reportHtml('First report'));
    researchReport($this->thread, reportHtml('First report'), ['parent_task_id' => $first->id], Artifact::PREVIOUS_REPORT_FILENAME);

    expect(researchReportFor($this->thread))->toMatchArray(['title' => 'First report', 'afterSequence' => $firstSequence, 'earlier' => []])
        ->and(collect(ThreadMilestonesData::for($this->thread))->where('key', 'research_report'))->toHaveCount(1);
});

it('has no report for a thread without one', function () {
    YakTask::factory()->success()->create(['thread_id' => $this->thread->id, 'mode' => TaskMode::Research]);

    expect(researchReportFor($this->thread))->toBeNull();
});

it('gives the thread page its research report', function () {
    researchReport($this->thread, reportHtml());

    $this->actingAs(User::factory()->create())->get("/threads/{$this->thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('researchReport.title', 'Which HTTP client retries idempotent requests')
        ->has('researchReport.figures', 3));
});
