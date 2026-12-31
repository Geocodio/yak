<?php

use App\Models\YakTask;
use App\Services\VoiceoverGenerator;
use Illuminate\Support\Facades\Storage;

// Opt in with a real key; this is the one test that reaches ElevenLabs.
it('generates two real mp3s with probeable durations', function (): void {
    Storage::fake('artifacts');
    config()->set('yak.video.elevenlabs.api_key', env('ELEVENLABS_API_KEY'));
    $task = YakTask::factory()->create();

    $result = app(VoiceoverGenerator::class)->generate($task, [
        'outro' => 'Not shown: the email.',
        'shots' => [['id' => 'intro', 'say' => 'The orders page now shows a total.']],
    ]);

    expect(array_keys((array) $result))->toBe(['intro', 'outro'])
        ->and($result['intro']['durationSeconds'])->toBeGreaterThan(0.5)
        ->and($result['outro']['durationSeconds'])->toBeGreaterThan(0.3);
})->skip(fn (): bool => blank(env('ELEVENLABS_API_KEY')), 'ELEVENLABS_API_KEY is not set; skipping the live ElevenLabs call.');
