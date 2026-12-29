<?php

namespace App\Mcp\Tools;

use App\Http\Resources\ArmedMergeData;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\PullRequests\RepositoryMergeSettings;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\Reviews\ReviewLoop;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('merge_pull_request')]
#[Description('Merge a pull request for the person of this turn, with their GitHub account, once its checks pass. Without `number` it is the pull request of this thread. With `number`, and `repo` as owner/name when it is not in the repository of this thread, it is any pull request that person may merge on GitHub: of a sub-thread, of another thread, or of none. Call it once for each pull request. Call it only when that person asked in their own message to merge that pull request. Yak merges the current head commit, or with `after_push` the commit you push at the end of this turn (only for a pull request of this thread). It does not merge when a new comment, review or commit comes in first, or when a check fails, changes are requested, a required approval is missing or the branch conflicts: it stops and asks the person. It never bypasses a branch rule, also not when the person is an admin. Name `repo` too when the thread has more than one open pull request. `method` is squash, merge or rebase; leave it out for the person\'s usual one. `cancel: true` cancels a waiting merge.')]
class MergePullRequest extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'repo' => $schema->string(),
            'number' => $schema->integer(),
            'after_push' => $schema->boolean(),
            'method' => $schema->string()->enum(RepositoryMergeSettings::METHODS),
            'cancel' => $schema->boolean(),
        ];
    }

    public function threadOnly(): bool
    {
        return true;
    }

    public function __construct(
        private readonly ArmedMerges $armedMerges,
        private readonly MergeOrder $mergeOrder,
        private readonly ReviewLoop $reviewLoop,
    ) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $identity = ThreadGhIdentity::for($thread->sharesParentSandbox() ? Thread::query()->withoutGlobalScopes()->findOrFail($thread->parent_thread_id) : $thread);

        if ($identity->kind === 'bot' || $identity->person === null) {
            throw new ToolRefused('Only a person who asked in Yak or Slack can have Yak merge, and this turn has none. A person merges from the pull request menu.');
        }

        $person = $identity->person;

        if ($identity->kind === 'read') {
            throw new ToolRefused("Yak merges with {$person->name}'s GitHub account, and they have not connected one. Call request_github_link with the reason `merge the pull request once its checks pass`.");
        }

        $number = $request->get('number');
        $row = $number === null ? $this->row($thread, $request->get('repo')) : $this->rowOfNumber($thread, $person, $request->get('repo'), $number);
        $isOutside = ! $row->exists || ! $this->mergeOrder->isInSet($thread, $row);
        $label = ($isOutside ? Repository::githubNameFor($row->repo) : '') . "#{$row->pull_request_number}";

        if ($request->get('cancel') === true) {
            $cancelled = $isOutside
                ? $this->armedMerges->askedBy($row, $thread, $person)->each(fn (ArmedMerge $armed) => $this->armedMerges->cancel($armed, $person))->count()
                : $this->armedMerges->cancelAll($row, $person);

            if ($cancelled === 0) {
                throw new ToolRefused('No merge of that pull request is waiting.');
            }

            return Response::text("Cancelled the merge of {$label}.");
        }

        if ($isOutside && $row->repo !== $thread->repo && $thread->hasPublicRepoLimits() && ! Repository::isKnownPublic($row->repo)) {
            throw new ToolRefused('This thread works in a public repo, so it can merge only in its own repo and in other public repos. The person can ask for this merge in a thread of the other repo, or merge on GitHub.');
        }

        $method = $request->get('method');
        $afterPush = $request->get('after_push') === true;

        if ($afterPush && $isOutside) {
            throw new ToolRefused('after_push works only for a pull request of this thread: your push does not reach another one.');
        }

        $headSha = $afterPush || ! $row->exists ? null : ($row->pull_request_head_sha ?? throw new ToolRefused('Yak does not know the head commit of that pull request yet. Try again in a minute.'));
        $armed = $this->armedMerges->arm($thread, $row, $person, $headSha, is_string($method) ? $method : null, 'thread');
        $data = ArmedMergeData::for($armed);
        $commit = match (true) {
            $afterPush => 'the commit you push at the end of this turn',
            $headSha === null => 'its current commit',
            default => 'commit ' . substr($headSha, 0, 7),
        };

        return Response::text("Armed: {$data['methodLabel']} for {$label} as {$person->name}, on {$commit}, once its checks pass and if GitHub lets them merge it. The thread shows a card with Cancel. If a comment, review or commit comes in first, or a check fails, Yak stops and asks {$person->name}. Tell them, in one sentence.");
    }

    private function row(Thread $thread, mixed $repo): ThreadRepository
    {
        $rows = $this->mergeOrder->forThread($thread)->filter(fn (ThreadRepository $row): bool => $row->isChangesRepo() && $row->hasOpenPullRequest());

        if (is_string($repo) && $repo !== '') {
            $rows = $rows->filter(fn (ThreadRepository $row): bool => strcasecmp($row->repo, $repo) === 0 || strcasecmp(Repository::githubNameFor($row->repo), $repo) === 0);
        }

        if ($rows->count() > 1) {
            throw new ToolRefused('This thread has more than one open pull request. Pass repo with one of: ' . $rows->pluck('repo')->implode(', ') . '.');
        }

        return $rows->first() ?? throw new ToolRefused('This thread has no open pull request' . (is_string($repo) && $repo !== '' ? " in {$repo}" : '') . '. Yak opens it after your turn ends; ask the person to ask again then, or merge from the pull request menu. For a pull request of another thread or repository, pass number, and repo as owner/name.');
    }

    /**
     * The pull request with this number: the row of the thread that holds it, or an unsaved one when no thread
     * that the person can see does.
     * GitHub decides later, in the check, whether it exists and whether the person may merge it.
     */
    private function rowOfNumber(Thread $thread, User $person, mixed $repo, mixed $number): ThreadRepository
    {
        $isRepoGiven = is_string($repo) && $repo !== '';
        $name = $isRepoGiven ? $repo : $thread->repo;
        $slug = Repository::resolveFromGitHub(null, $name)->slug ?? $name;

        // The name becomes part of a GitHub address that is called with the person's token.
        if (! is_int($number) || $number < 1 || preg_match('~^[a-z0-9_-]+/(?!\.{1,2}$)[a-z0-9_.-]+$~iD', Repository::githubNameFor($slug)) !== 1) {
            throw new ToolRefused('Pass number as the number of the pull request, and repo as owner/name.');
        }

        $own = $this->mergeOrder->forThread($thread)->filter(fn (ThreadRepository $row): bool => (! $isRepoGiven || $row->repo === $slug) && $row->pull_request_number === $number && $row->hasOpenPullRequest());

        if ($own->count() > 1) {
            throw new ToolRefused("This thread has more than one open pull request #{$number}. Pass repo with one of: " . $own->pluck('repo')->implode(', ') . '.');
        }

        if ($own->isNotEmpty()) {
            return $own->firstOrFail();
        }

        $row = ArmedMerge::rowWithoutThread($slug, $number);

        $held = $this->reviewLoop->rowOf((string) $row->pull_request_url);

        return $held?->thread !== null && Gate::forUser($person)->allows('view', $held->thread) ? $held : $row;
    }
}
