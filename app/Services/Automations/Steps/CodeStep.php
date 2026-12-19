<?php

namespace App\Services\Automations\Steps;

use App\Models\Repository;
use Closure;

/**
 * A step that Yak wrote, which finds, filters or delivers work before an agent runs. Owner: builtins.
 */
interface CodeStep
{
    /**
     * @param  array<string, mixed>  $settings  the settings of the step on the card
     * @param  Closure(string): void  $say  tells the person one line about what the step did
     * @return list<WorkItem>
     */
    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array;
}
