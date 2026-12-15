<?php

namespace App\Console\Commands;

use App\Console\Concerns\ReadsTypedInput;
use App\Models\Dataset;
use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSecrets;
use App\Services\Datasets\DatasetUpdates;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('yak:dataset-fetch {repository : Repository slug or GitHub name, such as acme/app} {--status : Only show the state of the newest update; change and start nothing}')]
#[Description('Turn on updates for a repository dataset when needed and start an update now, or show its state with --status')]
class DatasetFetchCommand extends Command
{
    use ReadsTypedInput;

    public function handle(DatasetUpdates $updates): int
    {
        $name = $this->stringArgument('repository');
        $repository = Repository::where('slug', $name)->orWhere('github_full_name', $name)->first();
        $isStatus = (bool) $this->option('status');
        $config = $repository === null ? null : DatasetConfig::fromRepository($repository);

        if ($isStatus && $repository !== null && $config !== null) {
            $dataset = $repository->dataset;

            if ($dataset === null) {
                $this->line("{$name} has no dataset yet.");

                return self::SUCCESS;
            }

            $this->showState($dataset, $config);

            return self::SUCCESS;
        }

        $dataset = $repository === null ? null : $updates->sync($repository);

        if ($dataset === null || $config === null) {
            $this->error($repository === null ? 'Unknown repository.' : "{$name} declares no data.");

            return self::FAILURE;
        }

        $this->showState($dataset, $config);

        if ($dataset->needsApproval($config)) {
            $refusal = $updates->enable($dataset, null, $config->loginNames(), $config->sizeGb);

            if ($refusal !== null) {
                $this->error($refusal);

                return self::FAILURE;
            }

            $logins = $config->loginNames() === [] ? 'no logins' : 'the logins ' . implode(', ', $config->loginNames());
            $size = $config->sizeGb === null ? 'no size limit' : "{$config->sizeGb} GB";
            $this->info("Turned on for {$name} with {$logins} and {$size}.");
        } else {
            $updates->retryNow($dataset);
        }

        $this->info('An update is queued. Run the command again with --status to read how it went.');

        return self::SUCCESS;
    }

    /** Prints the pause, the dataset status, the next check and the newest update: its status, error and last output line, with logins hidden. */
    private function showState(Dataset $dataset, DatasetConfig $config): void
    {
        $secrets = DatasetSecrets::for($config);

        if ($dataset->pause_reason !== null) {
            $this->line('Paused: ' . $this->printable($secrets->redact($dataset->pause_reason)));
        }

        $this->line("Dataset status: {$dataset->status->value}");
        $this->line('Next check: ' . ($dataset->next_check_at?->toDateTimeString() ?? 'none'));

        $update = $dataset->updates()->latest('id')->first();

        if ($update === null) {
            $this->line('No update has run yet.');

            return;
        }

        $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $update->output_tail)), fn (string $line): bool => $line !== ''));
        $this->line("Newest update: {$update->status->value}");
        $this->line('Error: ' . ($update->error === null ? 'none' : $this->printable($secrets->redact($update->error))));
        $this->line('Last output line: ' . ($lines === [] ? 'none' : $this->printable($secrets->redact((string) end($lines)))));
    }

    /** Text from a repository's command: no control characters, at most 300 characters, no console tags. */
    private function printable(string $text): string
    {
        $clean = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F\x{80}-\x{9F}]/u', '', $text);

        return OutputFormatter::escape(mb_substr($clean, 0, 300));
    }
}
