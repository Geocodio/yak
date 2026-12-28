<?php

namespace App\Actions;

use App\Models\Prompt;
use App\Models\PromptVersion;
use App\Prompts\PromptFixtures;
use App\Services\PromptResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Saves the text of a prompt as its next version, from the prompt editor and from a review tuning suggestion. The first
 * save also keeps the shipped text as a version, so a person can go back to it.
 */
class SavePrompt
{
    public function __construct(private readonly PromptResolver $resolver) {}

    /**
     * @throws ValidationException when the text does not render or uses a directive that prompts may not use
     */
    public function __invoke(string $slug, string $content): void
    {
        $errors = $this->resolver->validate($content, PromptFixtures::firstData($slug));

        if ($errors !== []) {
            throw ValidationException::withMessages(['content' => $errors[0]]);
        }

        // A prompt that shipped after the table was filled has no row until its first save.
        Prompt::query()->firstOrCreate(['slug' => $slug], ['is_customized' => false]);

        DB::transaction(function () use ($slug, $content): void {
            $prompt = Prompt::where('slug', $slug)->lockForUpdate()->firstOrFail();

            $hasVersions = PromptVersion::where('prompt_id', $prompt->id)->exists();
            $nextVersion = (int) PromptVersion::where('prompt_id', $prompt->id)->max('version') + 1;

            if (! $hasVersions) {
                PromptVersion::create([
                    'prompt_id' => $prompt->id,
                    'content' => $this->resolver->fileContent($slug),
                    'version' => $nextVersion,
                    'created_at' => now(),
                ]);
                $nextVersion++;
            }

            PromptVersion::create([
                'prompt_id' => $prompt->id,
                'content' => $content,
                'version' => $nextVersion,
                'created_at' => now(),
            ]);

            $prompt->content = $content;
            $prompt->is_customized = true;
            $prompt->save();
        });
    }
}
