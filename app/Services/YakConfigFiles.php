<?php

namespace App\Services;

use App\DataTransferObjects\ConfigSnapshot;
use App\Models\Repository;
use Symfony\Component\Yaml\Yaml;

/**
 * Renders a repository's `.yak/` files. Every YAML file is checked with
 * the same parser Yak reads with before it is returned.
 */
class YakConfigFiles
{
    public function __construct(
        private RepositoryConfigParser $parser,
    ) {}

    /**
     * An `AGENTS.md` that the repository already has stays as it is.
     *
     * @return array{files: array<string, string>, checksLostAppPin: list<string>}
     */
    public function forMigration(Repository $repository, ConfigSnapshot $snapshot): array
    {
        $policy = $repository->reviewPolicy();
        $checks = array_merge($policy['required_checks'], $policy['required_statuses']);

        $config = ['version' => 1];
        if (filled($repository->description)) {
            $config['description'] = $repository->description;
        }
        $config['ci'] = (string) $repository->ci_system;
        if (filled($repository->public_site_url)) {
            $config['walkthrough'] = ['public_site_url' => $repository->public_site_url];
        }
        $config['review'] = ['enabled' => (bool) $repository->pr_review_enabled];
        if ($repository->pr_review_path_excludes !== null) {
            $config['review']['exclude_paths'] = array_values($repository->pr_review_path_excludes);
        }

        $files = ['.yak/config.yml' => $this->render('config.yml', $config)];

        if (! empty($repository->preview_manifest)) {
            $files['.yak/preview.yml'] = $this->render('preview.yml', $repository->preview_manifest);
        }

        $instructions = trim((string) $repository->agent_instructions);
        if ($instructions !== '' && $snapshot->file('AGENTS.md') === null) {
            $this->assertValid('AGENTS.md', $instructions);
            $files['.yak/AGENTS.md'] = $instructions . "\n";
        }

        $lostAppPin = array_values(array_unique(array_column(
            array_filter($checks, fn (array $check): bool => ! empty($check['app_id']) || ! empty($check['creator_id'])),
            'name',
        )));

        return ['files' => $files, 'checksLostAppPin' => $lostAppPin];
    }

    /**
     * The `.yak/config.yml` of a repository with its review path filters replaced. Comments in the old file are not kept.
     *
     * @param  array<string, mixed>  $config  the parsed file
     * @param  list<string>  $patterns
     */
    public function withReviewExcludes(array $config, array $patterns): string
    {
        $config['review'] = [...(is_array($config['review'] ?? null) ? $config['review'] : []), 'exclude_paths' => $patterns];

        return $this->render('config.yml', $config);
    }

    /**
     * The `.yak/AGENTS.md` of a repository with a rule for reviews added, first under a heading of its own.
     */
    public function withReviewRule(string $content, string $rule): string
    {
        $heading = '## Pull request reviews';
        $added = preg_replace_callback('/^' . $heading . '[ \t]*\R+/m', fn (): string => "{$heading}\n\n{$rule}\n", $content, 1, $count);

        return $count === 1 ? (string) $added : ltrim(rtrim($content) . "\n\n{$heading}\n\n{$rule}\n");
    }

    /**
     * The `.yak/AGENTS.md` of a repository without a rule for reviews, and without the heading when no rule is left.
     */
    public function withoutReviewRule(string $content, string $rule): string
    {
        $content = (string) preg_replace('/^' . preg_quote($rule, '/') . '[ \t]*(?:\R|\z)/m', '', $content);
        $content = (string) preg_replace('/^## Pull request reviews[ \t]*(?:\R\s*)?(?=^#{1,2} |\z)/m', '', $content);

        return ltrim(rtrim($content) . "\n");
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return array<string, string>
     */
    public function forSetup(Repository $repository, array $manifest): array
    {
        $config = ['version' => 1];
        if (filled($repository->description)) {
            $config['description'] = $repository->description;
        }
        $config['ci'] = (string) $repository->ci_system;

        return [
            '.yak/config.yml' => $this->render('config.yml', $config),
            '.yak/preview.yml' => $this->render('preview.yml', $manifest),
        ];
    }

    /** @param list<array{name: string, approval: string, description: string}> $concerns */
    public function concerns(array $concerns): string
    {
        return $this->render('risk-profile.yml', [
            'version' => 2,
            'concerns' => array_map(fn (array $concern): array => [
                'name' => $concern['name'],
                'approval' => $concern['approval'],
                'description' => $concern['description'],
            ], $concerns),
        ]);
    }

    /** @param array<string, mixed> $data */
    private function render(string $file, array $data): string
    {
        $content = '# yaml-language-server: $schema=' . RepositoryConfigSchemas::url($file) . "\n"
            . Yaml::dump($data, 6, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);

        $this->assertValid($file, $content);

        return $content;
    }

    private function assertValid(string $file, string $content): void
    {
        $errors = $this->parser->parse($file, $content)['errors'];

        if ($errors !== []) {
            throw new \RuntimeException("Generated {$file} is invalid: " . implode('; ', $errors));
        }
    }
}
