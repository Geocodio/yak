<?php

namespace App\Support;

use App\Models\BranchDeployment;
use App\Models\Observation;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The words around one observation: what Yak saw as a title, and the facts behind it. Details come from the
 * observation's metadata; a row that was recorded without them falls back to its subject and summary.
 */
final readonly class ObservationStory
{
    /**
     * @param  array<int, string>  $branches  branch name by deployment id, from {@see self::previewBranches()}
     */
    public function __construct(private Observation $observation, private array $branches = []) {}

    /**
     * @param  Collection<int, Observation>  $observations
     * @return array<int, string>
     */
    public static function previewBranches(Collection $observations): array
    {
        $ids = $observations->map(fn (Observation $observation): int => self::deploymentId($observation))->filter()->unique()->values()->all();

        /** @var array<int, string> $branches */
        $branches = $ids === [] ? [] : BranchDeployment::query()->whereIn('id', $ids)->pluck('branch_name', 'id')->all();

        return $branches;
    }

    public function title(): string
    {
        $isRepeat = str_ends_with($this->observation->kind, '.already_claimed');

        return match ($this->observation->source) {
            'flaky-test' => $this->testTitle($isRepeat),
            'ci-failure' => $this->jobTitle($isRepeat),
            'preview-repair' => $this->previewTitle(),
            'sentry' => $this->text('title') ?? $this->quoted() ?? $this->observation->summary,
            'email' => $this->emailTitle(),
            default => $this->observation->summary,
        };
    }

    /**
     * @return list<array{label: string, values: list<string>, isCode: bool, url: ?string}>
     */
    public function facts(): array
    {
        $isCi = in_array($this->observation->source, ['flaky-test', 'ci-failure'], true);
        $commit = $this->text('commit_sha');
        $pullRequest = $this->text('pr_number');
        $branch = $this->observation->source === 'preview-repair' ? $this->previewBranch() : $this->text('branch');

        return array_values(array_filter([
            $isCi && $this->testClasses() !== [] ? self::fact(count($this->testClasses()) === 1 ? 'Test' : 'Tests', $this->testClasses(), isCode: true) : null,
            self::fact('Branch', [$branch], isCode: true),
            self::fact('Commit', [$commit === null ? null : substr($commit, 0, 9)], isCode: true),
            self::fact('Step', [$this->text('failed_step') ?? $this->phase()]),
            self::fact('Started by', [$this->text('event')], isCode: true),
            self::fact('Pull request', [$pullRequest === null ? null : trim("#{$pullRequest} " . $this->text('pr_title'))]),
            self::fact('From', [$this->text('from')]),
            $this->link(),
        ]));
    }

    public function error(): ?string
    {
        return $this->text('error');
    }

    /**
     * @param  list<?string>  $values
     * @return array{label: string, values: list<string>, isCode: bool, url: ?string}|null
     */
    private static function fact(string $label, array $values, bool $isCode = false, ?string $url = null): ?array
    {
        $values = array_values(array_filter($values, filled(...)));

        return $values === [] ? null : ['label' => $label, 'values' => $values, 'isCode' => $isCode, 'url' => $url];
    }

    /**
     * @return array{label: string, values: list<string>, isCode: bool, url: ?string}|null
     */
    private function link(): ?array
    {
        $url = $this->observation->reference_url;

        if ($url === null || ! Str::startsWith($url, ['https://', 'http://'])) {
            return null;
        }

        return match (true) {
            str_contains($url, '/pull/') => self::fact('Related', ['Open the pull request'], url: $url),
            $this->observation->source === 'sentry' => self::fact('Issue', ['View in Sentry'], url: $url),
            $this->observation->source === 'preview-repair' => self::fact('Preview', ['Open the preview'], url: $url),
            default => self::fact('Run', ['View the run'], url: $url),
        };
    }

    private function testTitle(bool $isRepeat): string
    {
        // The test runner cuts long names, so a PHP class that does not end in "Test" shows that a part is missing.
        $names = array_map(
            fn (string $class): string => class_basename($class) . (str_contains($class, '\\') && ! str_ends_with($class, 'Test') ? '…' : ''),
            $this->testClasses(),
        );

        if ($names === []) {
            return $this->observation->summary;
        }

        $subject = match (true) {
            count($names) > 2 => "{$names[0]} and " . (count($names) - 1) . ' more tests',
            default => implode(' and ', $names),
        };
        $isPlural = count($names) > 1;

        return $subject . match (true) {
            $isRepeat => $isPlural ? ' are still failing' : ' is still failing',
            default => $isPlural ? ' are failing' : ' is failing',
        };
    }

    private function jobTitle(bool $isRepeat): string
    {
        $job = Str::afterLast((string) $this->observation->subject, '.yml:');
        $job = str_starts_with($job, 'dynamic/') ? Str::afterLast($job, ':') : $job;

        if ($job === '') {
            return $this->observation->summary;
        }

        if ($isRepeat) {
            return "{$job} is still failing";
        }

        if ($this->text('evidence') === 'cross_branch') {
            return "{$job} fails on several branches";
        }

        $branch = $this->text('branch');

        return $branch === null ? "{$job} failed" : "{$job} failed on {$branch}";
    }

    private function previewTitle(): string
    {
        $branch = $this->previewBranch();

        return $branch === null ? $this->observation->summary : "The preview of {$branch} failed";
    }

    private function emailTitle(): string
    {
        $subject = $this->text('subject') ?? $this->quoted();

        return $subject === null ? 'An email arrived' : "Email: {$subject}";
    }

    /**
     * @return list<string>
     */
    private function testClasses(): array
    {
        if ($this->observation->source !== 'flaky-test') {
            return [];
        }

        $classes = $this->observation->metadata['test_classes'] ?? [$this->observation->subject];

        return array_values(array_filter(array_map(
            fn (mixed $class): string => is_string($class) ? trim(Str::before(Str::before($class, '::'), ' >')) : '',
            is_array($classes) ? $classes : [],
        )));
    }

    private function previewBranch(): ?string
    {
        return $this->text('branch') ?? $this->branches[self::deploymentId($this->observation)] ?? null;
    }

    private function phase(): ?string
    {
        $phase = $this->text('phase');

        return $phase === null ? null : Str::ucfirst(str_replace('_', ' ', $phase));
    }

    /**
     * The name that the summary of a Sentry issue or an email puts in double quotes.
     */
    private function quoted(): ?string
    {
        return preg_match('/"(.+)"/s', $this->observation->summary, $matches) === 1 ? $matches[1] : null;
    }

    private function text(string $key): ?string
    {
        $value = $this->observation->metadata[$key] ?? null;

        return is_scalar($value) && trim((string) $value) !== '' ? (string) $value : null;
    }

    private static function deploymentId(Observation $observation): int
    {
        return $observation->source === 'preview-repair' ? (int) Str::after((string) $observation->subject, 'deployment:') : 0;
    }
}
