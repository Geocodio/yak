<?php

namespace App\Services\Automations;

use App\Channels\GitHub\AppService;
use App\Enums\AutomationEffectKind;
use App\Enums\ThreadCloseReason;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Automations\UndoAutomationEffectJob;
use App\Models\ActionRun;
use App\Models\AutomationEffect;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Remote\ActionRuns;
use App\Services\Threads\ThreadCloser;

/**
 * The ledger of what runs did outside themselves, and the undo of the effects that can be taken back: a thread it
started (subject_ref is the thread's public id), an open pull request (subject_ref is `owner/repo#number` or the pull
request URL) and a label (subject_ref the same, `detail.label` the label). Everything else cannot be undone.
 */
class AutomationLedger
{
    /** `owner/repo#12`, or the address of a pull request or an issue. */
    private const string PULL_REQUEST = '~^(?:https://github\.com/)?([\w.-]+/[\w.-]+)(?:#|/(?:pull|issues)/)(\d+)~';

    /**
     * Writes one effect of a run.
     *
     * @param  string  $subjectType  what was touched, such as thread, pull_request, connection or memory
     * @param  string  $subjectRef  how to find it: a public id, a URL or a name
     * @param  array<string, mixed>  $detail  what a person needs to read about it; never a secret
     */
    public function record(AutomationRun $run, AutomationEffectKind $kind, string $subjectType, string $subjectRef, array $detail = [], bool $canUndo = false): AutomationEffect
    {
        return AutomationEffect::query()->create([
            'automation_id' => $run->automation_id,
            'automation_run_id' => $run->id,
            'kind' => $kind,
            'subject_type' => $subjectType,
            'subject_ref' => $subjectRef,
            'detail' => $detail,
            'can_undo' => $canUndo,
        ]);
    }

    /**
     * Why the effect cannot be undone, or null when it can.
     */
    public function refusalToUndo(AutomationEffect $effect): ?string
    {
        if ($effect->undone_at !== null) {
            return 'This was already undone.';
        }

        $isKnownKind = in_array($effect->kind, [AutomationEffectKind::ThreadStarted, AutomationEffectKind::PullRequestOpened, AutomationEffectKind::LabelAdded], true);

        return $isKnownKind && $effect->can_undo ? null : "This can't be undone.";
    }

    /**
     * Starts the undo for a person: the request answers at once and a queued job talks to GitHub or closes the thread.
     * A second click joins the run that is pending.
     */
    public function startUndo(AutomationEffect $effect, User $by): ActionRun
    {
        return ActionRuns::startAndDispatch($effect, 'automation-effect.undo', $by, fn (ActionRun $run) => UndoAutomationEffectJob::dispatch($run->id, $effect->id, $by->id));
    }

    /**
     * Does the undo. Called by the job, never by a request.
     *
     * @throws ThreadActionRefused when the work cannot be taken back, for example because it merged
     */
    public function undo(AutomationEffect $effect, User $by): void
    {
        $refusal = $this->refusalToUndo($effect);

        if ($refusal !== null) {
            throw ThreadActionRefused::because('not_undoable', $refusal);
        }

        match ($effect->kind) {
            AutomationEffectKind::ThreadStarted => $this->closeThread($effect),
            AutomationEffectKind::PullRequestOpened => $this->closePullRequest($effect),
            default => $this->removeLabel($effect),
        };

        $effect->forceFill(['undone_at' => now(), 'undone_by_user_id' => $by->id])->save();
    }

    public function threadOf(AutomationEffect $effect): ?Thread
    {
        return $effect->subject_type === 'thread' ? Thread::query()->withoutGlobalScopes()->where('public_id', $effect->subject_ref)->first() : null;
    }

    private function closeThread(AutomationEffect $effect): void
    {
        $thread = $this->threadOf($effect);

        if ($thread === null) {
            throw ThreadActionRefused::because('not_found', 'Yak cannot find this thread any more.');
        }

        app(ThreadCloser::class)->close($thread, ThreadCloseReason::Person->value);
    }

    private function closePullRequest(AutomationEffect $effect): void
    {
        [$slug, $number] = $this->pullRequestOf($effect);
        $row = ThreadRepository::query()->where('pull_request_number', $number)->whereIn('repo', [$slug, ...$this->slugsFor($slug)])->first();

        if ($row?->pull_request_state === 'merged') {
            throw ThreadActionRefused::because('merged', "This can't be undone: the pull request is merged.");
        }

        $pullRequest = app(AppService::class)->updatePullRequest($this->installationId(), $slug, $number, ['state' => 'closed']);

        if (($pullRequest['merged'] ?? false) === true) {
            throw ThreadActionRefused::because('merged', "This can't be undone: the pull request is merged.");
        }
    }

    private function removeLabel(AutomationEffect $effect): void
    {
        [$slug, $number] = $this->pullRequestOf($effect);
        $label = (string) ($effect->detail['label'] ?? '');

        if ($label === '') {
            throw ThreadActionRefused::because('not_undoable', "This can't be undone.");
        }

        app(AppService::class)->removeLabel($this->installationId(), $slug, $number, $label);
    }

    /** The GitHub name of the repository whose pull request or issue the effect touched. */
    public static function repositoryNameOf(AutomationEffect $effect): ?string
    {
        return preg_match(self::PULL_REQUEST, $effect->subject_ref, $parts) === 1 ? $parts[1] : null;
    }

    /**
     * @return array{0: string, 1: int} the GitHub name of the repository and the number
     */
    private function pullRequestOf(AutomationEffect $effect): array
    {
        $matched = preg_match(self::PULL_REQUEST, $effect->subject_ref, $parts) === 1;

        if (! $matched) {
            throw ThreadActionRefused::because('not_found', 'Yak cannot find this pull request.');
        }

        return [$parts[1], (int) $parts[2]];
    }

    /**
     * @return list<string> the slugs Yak knows the repository by
     */
    private function slugsFor(string $githubName): array
    {
        return array_values(Repository::query()->where('github_full_name', $githubName)->pluck('slug')->all());
    }

    private function installationId(): int
    {
        $installationId = (int) config('yak.channels.github.installation_id');

        if ($installationId === 0) {
            throw ThreadActionRefused::because('not_configured', 'GitHub is not connected, so Yak cannot undo this.');
        }

        return $installationId;
    }
}
