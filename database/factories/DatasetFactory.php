<?php

namespace Database\Factories;

use App\Models\Dataset;
use App\Models\DatasetUpdate;
use App\Models\Repository;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Dataset>
 */
class DatasetFactory extends Factory
{
    protected $model = Dataset::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->slug(1);

        return [
            'repository_id' => Repository::factory(),
            'name' => $name,
            'source_prefix' => 'data/' . $name,
            'version_key' => 'data/' . $name . '/CURRENT',
            'mount_path' => '/data/geo',
            'volume_name' => 'yak-data-' . $name,
        ];
    }

    public function command(): static
    {
        return $this->state([
            'source_prefix' => null,
            'version_key' => null,
            'command' => 'make download',
            'version_file' => 'VERSION',
            'secret_names' => ['DATA_TOKEN'],
        ]);
    }

    public function enabled(): static
    {
        return $this->state(['enabled_at' => now()])->afterMaking(function (Dataset $dataset): void {
            $dataset->approved_secret_names ??= $dataset->secret_names ?? ["S3 store ({$dataset->source_prefix})"];
        });
    }

    public function running(): static
    {
        return $this->afterCreating(fn (Dataset $dataset) => DatasetUpdate::factory()->running()->for($dataset)->create());
    }
}
