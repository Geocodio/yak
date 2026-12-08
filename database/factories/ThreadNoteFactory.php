<?php

namespace Database\Factories;

use App\Enums\NoteState;
use App\Enums\NoteSurface;
use App\Models\Thread;
use App\Models\ThreadNote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Read-side tests only: write-side tests go through the routes the product calls.
 *
 * @extends Factory<ThreadNote>
 */
class ThreadNoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $lines = ['const total = items.length;'];

        return [
            'thread_id' => Thread::factory(),
            'author_user_id' => null,
            'author_name' => 'Priya Nair',
            'number' => 1,
            'body' => 'Use the shared formatDate helper here.',
            'surface' => NoteSurface::Code,
            'anchor' => [
                'repo' => 'acme/widgets',
                'path' => 'resources/js/board/DealCard.tsx',
                'side' => 'new',
                'startLine' => 22,
                'endLine' => 22,
                'linesHash' => sha1(implode("\n", $lines)),
                'lines' => $lines,
            ],
            'state' => NoteState::Ready,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (): array => ['state' => NoteState::Sent, 'send_key' => fake()->uuid(), 'sent_at' => now()]);
    }

    public function done(): static
    {
        return $this->state(fn (): array => [
            'state' => NoteState::Done,
            'send_key' => fake()->uuid(),
            'sent_at' => now()->subMinute(),
            'answered_at' => now(),
            'outcome' => 'done',
            'outcome_summary' => 'Switched to the shared helper.',
        ]);
    }

    public function outdated(): static
    {
        return $this->state(fn (): array => ['state' => NoteState::Outdated]);
    }
}
