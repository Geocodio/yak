<?php

namespace App\Services;

use App\Ai\Agents\TaskIntentClassifier;
use App\Enums\TaskMode;
use Illuminate\Support\Facades\Log;

class TaskIntentClassification
{
    /** One word of answer; the jobs that ask have to outlive a call that hangs. */
    private const int TIMEOUT_SECONDS = 20;

    /** @param  TaskMode  $unsure  the answer when the classifier is off, fails or says something else */
    public function classify(string $description, TaskMode $unsure = TaskMode::Fix): TaskMode
    {
        if (! (bool) config('yak.intent_classifier.enabled', true)) {
            return $unsure;
        }

        try {
            $response = (new TaskIntentClassifier)->prompt($description, timeout: self::TIMEOUT_SECONDS);
            $word = strtolower(trim((string) $response));

            return match ($word) {
                'research' => TaskMode::Research,
                'fix' => TaskMode::Fix,
                default => $unsure,
            };
        } catch (\Throwable $e) {
            Log::warning('TaskIntentClassification failed — falling back to ' . $unsure->value, [
                'error' => $e->getMessage(),
            ]);

            return $unsure;
        }
    }
}
