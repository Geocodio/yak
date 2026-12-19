<?php

namespace App\Services\ReviewTuning;

use App\Contracts\SandboxShell;
use App\Models\Thread;
use App\Services\PromptResolver;
use Carbon\CarbonImmutable;

/**
 * Puts the feedback file of the weekly "Tune PR reviews" run in the sandbox, outside the checkout, and renders the
 * prompt that points at it. The run reads from Opus, which suits reading a month of feedback in one sitting.
 */
final class ReviewTuningFiles
{
    public const PATH = '/home/yak/review-tuning/input.json';

    public const MODEL = 'opus';

    public function __construct(private readonly ReviewTuningInput $input) {}

    public function prompt(): string
    {
        return app(PromptResolver::class)->render('tasks-tune-pr-reviews', [
            ...$this->input->promptData(),
            'inputPath' => self::PATH,
            'weeks' => ReviewTuningMetrics::WEEKS,
        ]);
    }

    /**
     * @throws \RuntimeException when the file cannot be written
     */
    public function stage(SandboxShell $shell, Thread $thread, CarbonImmutable $end): void
    {
        $thread->forceFill(['model' => self::MODEL])->save();

        $directory = escapeshellarg(dirname(self::PATH));
        $result = $shell->run('', "mkdir -p {$directory} && cat > " . escapeshellarg(self::PATH), timeout: 60, input: (string) json_encode($this->input->build($end), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        if ($result->failed()) {
            throw new \RuntimeException('Could not write the review feedback file: ' . trim($result->errorOutput()));
        }
    }
}
