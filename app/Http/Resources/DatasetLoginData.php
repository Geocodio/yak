<?php

namespace App\Http\Resources;

use App\Models\DatasetLogin;
use App\Models\Repository;
use App\Models\RepositoryConfigFile;
use App\Services\Datasets\DatasetSecrets;

/**
 * The rows of the Dataset logins page: names without a value that Yak can read, values that are only on the
 * server, then the saved ones. No row holds a value. Mirrored by `DatasetLoginRow` in `resources/js/types/datasets.ts`.
 */
final class DatasetLoginData
{
    private const ORDER = ['missing' => 0, 'server' => 1, 'saved' => 2];

    /**
     * @return list<array{id: ?int, name: string, state: 'saved'|'server'|'missing', askedBy: list<array{id: int, slug: string}>, hiddenAskers: int, changedAt: ?string, changedBy: ?string, isOnServer: bool}>
     */
    public static function rows(): array
    {
        $saved = DatasetLogin::query()->with('updatedBy:id,name')->get()->keyBy('name');
        $onServer = DatasetSecrets::serverNames();
        $visible = Repository::query()->orderBy('slug')->pluck('slug', 'id')->all();
        $asking = [];

        foreach (RepositoryConfigFile::query()->where('name', 'config.yml')->get(['repository_id', 'data']) as $file) {
            foreach ((array) data_get($file->data, 'data.secrets', []) as $name) {
                $asking[(string) $name][] = $file->repository_id;
            }
        }

        $rows = [];

        foreach (array_unique([...$saved->keys()->all(), ...$onServer, ...array_keys($asking)]) as $name) {
            $login = $saved->get($name);
            $ids = $asking[$name] ?? [];
            // From the ordered list, so the slugs are in order.
            $shown = array_intersect_key($visible, array_flip($ids));
            $rows[] = [
                'id' => $login?->id,
                'name' => $name,
                'state' => match (true) {
                    $login !== null => DatasetSecrets::savedValue($login) === null ? 'missing' : 'saved',
                    in_array($name, $onServer, true) => 'server',
                    default => 'missing',
                },
                'askedBy' => array_map(fn (int $id, string $slug): array => ['id' => $id, 'slug' => $slug], array_keys($shown), array_values($shown)),
                'hiddenAskers' => count($ids) - count($shown),
                'changedAt' => $login?->updated_at?->toIso8601String(),
                'changedBy' => $login?->updatedBy?->name,
                'isOnServer' => in_array($name, $onServer, true),
            ];
        }

        usort($rows, fn (array $left, array $right): int => [self::ORDER[$left['state']], $left['name']] <=> [self::ORDER[$right['state']], $right['name']]);

        return $rows;
    }
}
