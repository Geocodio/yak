<?php

namespace Database\Factories;

use App\Enums\UsageWindow;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClaudeAccountUsageSample>
 */
class ClaudeAccountUsageSampleFactory extends Factory
{
    protected $model = ClaudeAccountUsageSample::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $recordedAt = CarbonImmutable::now();

        return [
            'claude_account_id' => ClaudeAccount::factory(),
            'window' => UsageWindow::SevenDay,
            'utilisation' => 0.5,
            'status' => 'allowed',
            'resets_at' => $recordedAt->addDays(3),
            'bucket_at' => $recordedAt->setTime($recordedAt->hour, intdiv($recordedAt->minute, 5) * 5),
            'recorded_at' => $recordedAt,
        ];
    }

    public function at(CarbonImmutable $recordedAt): static
    {
        return $this->state([
            'bucket_at' => $recordedAt->setTime($recordedAt->hour, intdiv($recordedAt->minute, 5) * 5),
            'recorded_at' => $recordedAt,
        ]);
    }

    public function fiveHour(): static
    {
        return $this->state(['window' => UsageWindow::FiveHour]);
    }
}
