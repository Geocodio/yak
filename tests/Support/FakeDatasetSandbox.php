<?php

namespace Tests\Support;

use App\DataTransferObjects\DatasetUnitState;
use App\Models\Dataset;
use App\Models\Repository;
use App\Services\Datasets\DatasetConfig;
use App\Services\Datasets\DatasetSandbox;
use App\Services\Datasets\DatasetSecrets;
use App\Services\Datasets\DatasetVolumes;
use App\Services\IncusSandboxManager;
use Closure;
use Throwable;

/**
 * A data sandbox for tests of the update state machine: it records each call, answers with what the
 * test set, and fails a call when the test put a failure under its name.
 */
class FakeDatasetSandbox extends DatasetSandbox
{
    /** @var list<string> */
    public array $calls = [];

    public DatasetUnitState $unit = DatasetUnitState::Running;

    public ?string $fingerprint = 'fingerprint-1';

    public string $tail = '';

    /** @var array<string, string> the logins that start() got */
    public array $startedWith = [];

    /** Runs at the end of create(), as a change of the world while the sandbox is made. */
    public ?Closure $afterCreate = null;

    /** Runs at the start of each call with its name, e.g. to move the clock. */
    public ?Closure $onCall = null;

    /** @var array<string, Throwable> */
    public array $failures = [];

    public function __construct()
    {
        parent::__construct(app(DatasetVolumes::class), app(IncusSandboxManager::class));
    }

    public function create(Dataset $dataset, Repository $repository, DatasetConfig $config): ?string
    {
        $this->record('create');
        $this->afterCreate?->__invoke();

        return $config->isCommand() ? str_repeat('a', 40) : null;
    }

    public function start(Dataset $dataset, DatasetConfig $config, DatasetSecrets $secrets, array $versions): void
    {
        $this->startedWith = $secrets->environment();
        $this->record('start');
    }

    public function state(string $sandbox): DatasetUnitState
    {
        $this->record('state');

        return $this->unit;
    }

    public function outputTail(string $sandbox, DatasetSecrets $secrets): string
    {
        $this->record('outputTail');

        return $secrets->redact($this->tail);
    }

    public function fingerprint(string $sandbox): ?string
    {
        $this->record('fingerprint');

        return $this->fingerprint;
    }

    public function stop(string $sandbox): void
    {
        $this->record('stop');
    }

    public function remove(string $sandbox): void
    {
        $this->record('remove');
    }

    public function count(string $call): int
    {
        return count(array_filter($this->calls, fn (string $name): bool => $name === $call));
    }

    private function record(string $call): void
    {
        $this->calls[] = $call;
        $this->onCall?->__invoke($call);

        if (isset($this->failures[$call])) {
            throw $this->failures[$call];
        }
    }
}
