<?php

namespace App\Services\Automations\Tools;

use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;

/**
 * Serves one automation tool for the router.
 *
 * Owner: setup
 */
class AutomationInventoryHandler
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function handle(Thread $thread, array $input): YakToolResult
    {
        return new YakToolResult(true, 'This tool is not available yet.');
    }
}
