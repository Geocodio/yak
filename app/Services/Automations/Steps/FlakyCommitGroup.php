<?php

namespace App\Services\Automations\Steps;

use App\DataTransferObjects\CIBuildFailure;
use App\Models\Repository;
use Illuminate\Support\Collection;

/**
 * The tests that failed at one commit of the default branch: one breakage, one piece of work.
 *
 * @phpstan-import-type Test from FlakyTestStep
 */
final readonly class FlakyCommitGroup
{
    /**
     * @param  Collection<int, Test>  $tests
     */
    public function __construct(public Repository $repository, public string $commitSha, public Collection $tests) {}

    public function key(): string
    {
        return CIBuildFailure::commitExternalId($this->repository->slug, $this->commitSha);
    }

    public function title(): string
    {
        $entries = FlakyTestStep::contextEntries($this->tests);

        return count($entries) === 1
            ? "Fix flaky test: {$entries[0]['test_name']}"
            : 'Fix ' . count($entries) . " tests failing at {$this->repository->default_branch} " . substr($this->commitSha, 0, 7);
    }

    public function toItem(): WorkItem
    {
        return new WorkItem($this->key(), $this->title(), $this->url(), $this->facts());
    }

    public function url(): string
    {
        return $this->canonical()->buildUrl;
    }

    public function canonical(): CIBuildFailure
    {
        /** @var Test $first */
        $first = $this->tests->first();

        return $first['failure'];
    }

    /**
     * The task context that the agent prompt of a flaky test reads.
     *
     * @return array<string, mixed>
     */
    public function facts(): array
    {
        return [
            'tests' => FlakyTestStep::contextEntries($this->tests),
            'commit_sha' => $this->commitSha,
            'build_url' => $this->canonical()->buildUrl,
            'build_id' => $this->canonical()->buildId,
        ];
    }

    /**
     * The same group without the tests that another pass claimed in the meantime.
     *
     * @param  array<string, mixed>  $liveClasses
     */
    public function without(array $liveClasses): self
    {
        return new self($this->repository, $this->commitSha, $this->tests->reject(
            fn (array $t): bool => isset($liveClasses[$t['failure']->testClass()]),
        )->values());
    }
}
