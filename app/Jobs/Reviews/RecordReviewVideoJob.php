<?php

namespace App\Jobs\Reviews;

use App\Contracts\AgentRunner;
use App\Facades\Prompts;
use App\Models\Repository;
use App\Models\ReviewCaseSet;
use App\Services\ArtifactPersister;
use App\Services\IncusSandboxManager;
use App\Services\Reviews\App\ReviewCaseRunner;
use App\Services\Reviews\ReviewQuestionContext;
use App\Services\SandboxArtifactCollector;
use App\Services\Telemetry\RunRecorder;
use App\Support\SecretRedactor;
use Illuminate\Support\Str;
use RuntimeException;

/** Films a pull request that was made outside Yak. The video shows only in Yak: the task knows no pull request address. */
class RecordReviewVideoJob extends ReviewSandboxJob
{
    protected function work(AgentRunner $agent, RunRecorder $recorder, Repository $repository): string
    {
        $context = $this->context();
        $number = (int) $context['pr_number'];
        $this->atStep('start');
        $app = $this->openSandbox($repository, (string) $context['head_sha']);
        $recorder->mark('sandbox_create');

        if ($app['error'] !== null) {
            throw new RuntimeException($app['error']);
        }

        app(ReviewCaseRunner::class)->install($this->container);
        $this->atStep('film');
        $plan = ReviewCaseSet::query()->where('repository_id', $repository->id)->where('pr_number', $number)->whereNull('user_id')->where('status', 'ready')->latest('id')->first()?->plan;

        $result = $this->runAgent($agent, $recorder, Prompts::render('tasks-review-video', [
            'pullRequest' => app(ReviewQuestionContext::class)->of(null, $repository, $number)['text'],
            'baseSha' => (string) $context['base_sha'],
            'appUrl' => $app['url'],
            'cases' => $plan === null ? null : json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ]));

        $this->atStep('render');
        SandboxArtifactCollector::collect(app(IncusSandboxManager::class), $this->container, $this->task);
        SandboxArtifactCollector::exclusive($this->task, fn (): array => ArtifactPersister::persist($this->task));

        // The render needs both, and starts for neither of them alone.
        if ($this->task->artifacts()->whereIn('role', ['manifest', 'script'])->distinct()->count('role') < 2) {
            throw new RuntimeException('Yak filmed nothing. ' . Str::limit(SecretRedactor::redact($result->resultSummary), 600));
        }

        return "Filmed PR #{$number}";
    }

    protected function ended(string $error): void
    {
        // The Video place reads the task itself.
    }

    /**
     * @param  'film'|'render'|'start'  $step
     */
    private function atStep(string $step): void
    {
        $this->task->update(['context' => json_encode([...$this->context(), 'step' => $step], JSON_THROW_ON_ERROR)]);
    }
}
