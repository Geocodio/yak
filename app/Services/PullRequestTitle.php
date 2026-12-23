<?php

namespace App\Services;

use App\Ai\Agents\PullRequestTitleWriter;
use App\Models\Repository;
use App\Models\YakTask;
use App\Services\PullRequestDescription\WorkReport;
use Illuminate\Support\Facades\Log;

class PullRequestTitle
{
    public const int MAX_LENGTH = 70;

    public function generate(YakTask $task): ?string
    {
        if (! (bool) config('yak.pr_title_writer.enabled', true)) {
            return null;
        }

        $isPublic = Repository::isPublicByName((string) $task->repo);

        $report = WorkReport::forTask($task);

        if ($isPublic && ! filled($report)) {
            return null;
        }

        // The request of a public repo's task stays out of the prompt: its answer becomes a public title.
        $input = $isPublic ? '' : "Task request:\n{$task->description}";

        if (filled($report)) {
            $input .= ($isPublic ? '' : "\n\n") . "What was done:\n{$report}";
        }

        return $this->write($input, ['task_id' => $task->id]);
    }

    /**
     * A title for a branch from the subjects of its commits, which are public wherever the branch is.
     *
     * @param  list<string>  $subjects
     */
    public function fromCommits(array $subjects): ?string
    {
        if ($subjects === [] || ! (bool) config('yak.pr_title_writer.enabled', true)) {
            return null;
        }

        return $this->write("What was done:\n- " . implode("\n- ", $subjects), ['commits' => count($subjects)]);
    }

    /**
     * @param  array<string, int>  $context
     */
    private function write(string $input, array $context): ?string
    {
        try {
            $response = (new PullRequestTitleWriter)->prompt($input);
            $title = trim((string) $response, " \n\r\t\"'`");

            if ($title === '' || strcasecmp($title, 'NONE') === 0 || str_contains($title, "\n")) {
                return null;
            }

            if (mb_strlen($title) > self::MAX_LENGTH) {
                $title = mb_substr($title, 0, self::MAX_LENGTH - 3) . '...';
            }

            return $title;
        } catch (\Throwable $e) {
            Log::channel('yak')->warning('PR title generation failed', $context + ['error' => $e->getMessage()]);

            return null;
        }
    }
}
