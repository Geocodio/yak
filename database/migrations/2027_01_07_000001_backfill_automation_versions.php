<?php

use App\Models\Automation;
use App\Services\Automations\AutomationVersions;
use Illuminate\Database\Migrations\Migration;

/**
 * Data only: version 1 for every automation, the list of repositories from the single one, and the consent of the active ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        $versions = app(AutomationVersions::class);

        Automation::query()->whereNull('current_version_id')->chunkById(100, function ($automations) use ($versions): void {
            foreach ($automations as $automation) {
                if ($automation->repositories === null && $automation->repository !== null) {
                    $automation->forceFill(['repositories' => [$automation->repository]]);
                }

                $version = $versions->snapshot($automation, $automation->createdBy, 'Before versions');

                if ($version !== null && $automation->is_active) {
                    $automation->forceFill(['consented_version_id' => $version->id])->save();
                }
            }
        });
    }
};
