<?php

namespace Database\Factories;

use App\Enums\TemplateCopyStatus;
use App\Models\SandboxTemplateCopy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SandboxTemplateCopy>
 */
class SandboxTemplateCopyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $slug = fake()->unique()->slug(2);

        return [
            'server' => 'runner-1',
            'repository_id' => null,
            'source' => "yak-tpl-{$slug}/ready-v1",
            'version' => '1',
            'container' => "yak-tpl-{$slug}-v1",
            'status' => TemplateCopyStatus::Pending,
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (): array => ['status' => TemplateCopyStatus::Ready, 'ready_at' => now()]);
    }
}
