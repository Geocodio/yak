<?php

namespace App\Services\Datasets;

use App\Channels\Slack\SlackText;
use App\Mail\DatasetProblemMail;
use App\Models\Dataset;
use App\Models\User;
use App\Services\PersonMessages;
use App\Services\Repositories\RepositoryPeople;

/**
 * Tells every admin who can open the repository once when a dataset does not download: at the first download, or after 7 days without
 * a successful check. The mark `admins_notified_at` stays until an update succeeds.
 */
class DatasetNotifier
{
    private const STALE_DAYS = 7;

    public function __construct(private readonly PersonMessages $messages) {}

    /** `$pause` is the sentence of a refusal; it is the message when the dataset has no output line. */
    public function problem(Dataset $dataset, ?string $pause = null): void
    {
        $lastSuccess = $dataset->checked_at ?? $dataset->last_fetched_at;
        $isWorthTelling = $dataset->current_version_id === null || $lastSuccess === null || $lastSuccess->lte(now()->subDays(self::STALE_DAYS));

        if ($dataset->admins_notified_at !== null || ! $isWorthTelling) {
            return;
        }

        $repository = $dataset->repository;
        $name = $repository->github_full_name ?? $repository->slug;
        $line = $this->lastLine($dataset);
        $detail = $line !== '' ? ' Last output: `' . SlackText::escape(str_replace('`', '', $line)) . '`.' : ($pause === null ? '' : ' ' . SlackText::escape($pause));
        $text = 'The data of ' . SlackText::escape($name) . ' does not download.'
            . $detail
            . ' Sandboxes keep the data they have. Retry on the server with `php artisan yak:dataset-fetch ' . SlackText::escape($repository->slug) . '`.';

        // The text is built first; the mark is set before sending, so a delivery that fails halfway never repeats the notice.
        $dataset->update(['admins_notified_at' => now()]);

        $admins = User::query()->admins();
        app(RepositoryPeople::class)->scopePeople($admins, $repository);

        $this->messages->send(array_values($admins->get()->all()), $text, new DatasetProblemMail($name, $line, $repository->slug, $line === '' ? (string) $pause : ''), 'Dataset');
    }

    private function lastLine(Dataset $dataset): string
    {
        $tail = (string) $dataset->updates()->latest('id')->value('output_tail');
        $lines = array_values(array_filter(array_map('trim', explode("\n", $tail)), fn (string $line): bool => $line !== ''));
        $line = (string) end($lines);
        $config = DatasetConfig::fromRepository($dataset->repository);

        return mb_substr($config === null ? $line : DatasetSecrets::for($config)->redact($line), 0, 300);
    }
}
