<?php

namespace App\Console\Commands;

use App\Support\Changelog\Changelog;
use App\Support\Changelog\ChangelogEntryParser;
use Illuminate\Console\Command;

class ChangelogCheckCommand extends Command
{
    protected $signature = 'changelog:check';

    protected $description = 'Validate every changelog entry';

    public function handle(): int
    {
        $failed = false;

        foreach (Changelog::files((string) config('yak.changelog.path')) as $file) {
            foreach (ChangelogEntryParser::validate($file) as $problem) {
                $this->line(basename($file) . ': ' . $problem);
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
