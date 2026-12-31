<?php

use App\Models\CiJobFailure;
use Illuminate\Database\UniqueConstraintViolationException;

it('keeps one row per job and prunes failures older than the retention', function (): void {
    config()->set('yak.ci_scan.observation_retention_days', 30);
    $old = CiJobFailure::factory()->create(['job_id' => 42, 'failed_at' => now()->subDays(31)]);
    $recent = CiJobFailure::factory()->create(['failed_at' => now()->subDays(29)]);

    expect(fn () => CiJobFailure::factory()->create(['job_id' => 42]))->toThrow(UniqueConstraintViolationException::class);

    $this->artisan('model:prune', ['--model' => CiJobFailure::class])->assertSuccessful();

    expect(CiJobFailure::pluck('id')->all())->toBe([$recent->id]);
});

it('knows a job that runs tests by its name', function (string $name, bool $isTestJob): void {
    expect((new CiJobFailure(['job_name' => $name]))->isTestJob())->toBe($isTestJob);
})->with([
    ['Test (Main)', true],
    ['Security Audit', false],
    ['Notify Slack (tests)', false],
]);
