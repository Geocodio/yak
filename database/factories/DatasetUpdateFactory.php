<?php

namespace Database\Factories;

use App\Enums\DatasetUpdateStatus;
use App\Models\Dataset;
use App\Models\DatasetUpdate;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DatasetUpdate>
 */
class DatasetUpdateFactory extends Factory
{
    protected $model = DatasetUpdate::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dataset_id' => Dataset::factory(),
            'status' => DatasetUpdateStatus::Starting,
            'started_at' => now(),
        ];
    }

    public function running(): static
    {
        return $this->state(['status' => DatasetUpdateStatus::Running]);
    }
}
