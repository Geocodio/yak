<?php

namespace Database\Factories;

use App\Models\AskMessage;
use App\Models\AskPicture;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A screenshot, unless it is {@see drawing()}.
 *
 * @extends Factory<AskPicture>
 */
class AskPictureFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'ask_message_id' => AskMessage::factory()->answered(),
            'is_drawing' => false,
            'title' => 'The invoices page',
            'width' => 1440,
            'height' => 900,
            'body' => base64_encode('webp bytes'),
        ];
    }

    public function drawing(): static
    {
        return $this->state([
            'is_drawing' => true,
            'title' => 'How invoices go out',
            'width' => 640,
            'height' => 260,
            'body' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 640 260"><text x="10" y="30">Invoice</text></svg>',
        ]);
    }
}
