<?php

namespace App\Services\Automations\Steps;

use App\Models\Repository;
use Closure;

/**
 * A step that Yak wrote, which finds and filters work before an agent runs. It is listed in {@see AutomationSteps}.
 * A step that writes while it filters (a claim, an observation) writes nothing on a dry run.
 */
interface CodeStep
{
    /**
     * The name the card stores in its list of steps.
     */
    public function name(): string;

    /**
     * What the person reads on the card.
     */
    public function label(): string;

    /**
     * The settings of the step and the value each has until the card says otherwise.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array;

    /**
     * @param  array<string, mixed>  $settings  the settings of the step on the card; a missing key means its default
     * @param  Closure(string): void  $say  tells the person one line about what the step did
     * @return list<WorkItem>
     */
    public function items(Repository $repository, array $settings, bool $isDryRun, Closure $say): array;
}
