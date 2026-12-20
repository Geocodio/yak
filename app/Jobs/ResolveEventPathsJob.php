<?php

namespace App\Jobs;

use App\Channels\GitHub\AppService;
use App\Enums\AutomationEventKind;
use App\Models\Automation;
use App\Models\Repository;
use App\Services\Automations\AutomationEvents;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Asks GitHub which files a pull request changed, for the automation whose event filter names paths, and keeps the
 * event when they match. A webhook never waits for GitHub, so this runs on the queue.
 */
class ResolveEventPathsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<int>  $originChain
     */
    public function __construct(
        public int $automationId,
        public string $kind,
        public ?string $repository,
        public array $payload,
        public string $dedupeKey,
        public ?int $originAutomationId,
        public int $triggerDepth,
        public array $originChain = [],
    ) {
        $this->onQueue('yak-poll');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(AppService $github, AutomationEvents $events): void
    {
        $automation = Automation::query()->find($this->automationId);
        $repository = $this->repository === null ? null : Repository::query()->where('slug', $this->repository)->first();

        if ($automation === null || ! $automation->is_active || $repository === null) {
            return;
        }

        // Every automation with a paths filter has its own job for the same event; the first one asks GitHub, the others read this.
        $files = Cache::remember(
            "resolve-event-paths:{$repository->github_full_name}:{$this->payload['number']}:{$this->kind}:{$this->dedupeKey}",
            now()->addMinutes(2),
            fn (): array => $github->listPullRequestFilesOrFail((int) config('yak.channels.github.installation_id'), (string) $repository->github_full_name, (int) $this->payload['number']),
        );
        $payload = [...$this->payload, 'paths' => array_slice(array_values(array_filter(array_column($files, 'filename'), is_string(...))), 0, 300)];
        $kind = AutomationEventKind::from($this->kind);

        if ($events->matches($automation, $kind, $this->repository, $payload)) {
            $events->store($automation, $kind, $this->repository, $payload, $this->dedupeKey, $this->originAutomationId, $this->triggerDepth, $this->originChain);
        }
    }
}
