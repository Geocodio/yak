<?php

namespace App\Services;

use App\Enums\TaskMode;
use App\Jobs\ResearchYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Str;

class ConcernsDraft
{
    public function start(Repository $repository, string $source = 'cli'): YakTask
    {
        $task = YakTask::create([
            'repo' => $repository->slug,
            'external_id' => 'risk-profile-' . Str::uuid(),
            'mode' => TaskMode::Research, 'source' => $source,
            'description' => app(PromptResolver::class)->render('tasks-risk-profile'),
            'context' => json_encode(['risk_profile_draft' => true]),
            'responsible_name' => app(ResponsiblePersonResolver::class)->resolve(null, null, $repository->slug),
        ]);
        app(AgentJobDispatcher::class)->dispatch($task, ResearchYakJob::class);

        return $task;
    }

    /**
     * Validates the agent's concerns JSON with the same rules as a version 2
     * `.yak/risk-profile.yml`, and rejects any key beyond the three concern fields.
     *
     * @return list<array{name: string, approval: string, description: string}>
     *
     * @throws \RuntimeException
     */
    public static function parse(string $output): array
    {
        $json = trim($output);
        if (preg_match('/```json\s*(.*?)\s*```/s', $json, $match) === 1) {
            $json = $match[1];
        }

        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Concerns draft is not valid JSON: ' . $e->getMessage());
        }

        if (! is_array($data) || array_keys($data) !== ['concerns'] || ! is_array($data['concerns']) || ! array_is_list($data['concerns'])) {
            throw new \RuntimeException('Concerns draft must be an object with only a "concerns" list.');
        }

        $count = count($data['concerns']);
        if ($count < 1 || $count > 8) {
            throw new \RuntimeException("Concerns draft must have 1 to 8 concerns, got {$count}.");
        }

        foreach ($data['concerns'] as $concern) {
            if (! is_array($concern) || array_diff(array_keys($concern), ['name', 'approval', 'description']) !== []) {
                throw new \RuntimeException('Each concern may only have name, approval and description.');
            }
            foreach (['name', 'approval', 'description'] as $field) {
                if (! is_string($concern[$field] ?? null)) {
                    throw new \RuntimeException("Each concern needs a string {$field}.");
                }
            }
        }

        $concerns = array_map(fn (array $concern): array => [
            'name' => $concern['name'],
            'approval' => $concern['approval'],
            'description' => $concern['description'],
        ], $data['concerns']);

        // Rendering validates the file against the parser and throws RuntimeException.
        app(YakConfigFiles::class)->concerns($concerns);

        return $concerns;
    }
}
