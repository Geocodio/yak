<?php

namespace App\Mcp\Tools;

use App\Http\Resources\ArmedMergeData;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ArmedMerge;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\ArmedMerges;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\PullRequests\RepositoryMergeSettings;
use App\Services\Threads\Repos\ThreadGhIdentity;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('merge_pull_request')]
#[Description('Merge a pull request of this thread for the person of this turn, with their GitHub account, once its checks pass. Call it only when that person asked for a merge in their own message. Yak merges the current head commit, or with `after_push` the commit you push at the end of this turn. It does not merge when a new comment, review or commit comes in first, or when a check fails, changes are requested, a required approval is missing or the branch conflicts: it stops and asks the person. It never bypasses a branch rule, also not when the person is an admin. Name `repo` when the thread has more than one open pull request. `method` is squash, merge or rebase; leave it out for the person\'s usual one. `cancel: true` cancels a waiting merge.')]
class MergePullRequest extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'repo' => $schema->string(),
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

        $row = $this->row($thread, $request->get('repo'));

        if ($request->get('cancel') === true) {
            $armed = ArmedMerge::query()->open()->where('thread_repository_id', $row->id)->latest('id')->first() ?? throw new ToolRefused('No merge of that pull request is waiting.');
            $this->armedMerges->cancel($armed, $person);

            return Response::text("Cancelled the merge of #{$row->pull_request_number}.");
        }

        $method = $request->get('method');
        $afterPush = $request->get('after_push') === true;
        $headSha = $afterPush ? null : ($row->pull_request_head_sha ?? throw new ToolRefused('Yak does not know the head commit of that pull request yet. Try again in a minute.'));
        $armed = $this->armedMerges->arm($thread, $row, $person, $headSha, is_string($method) ? $method : null, 'thread');
        $data = ArmedMergeData::for($armed);
        $commit = $afterPush ? 'the commit you push at the end of this turn' : 'commit ' . substr((string) $headSha, 0, 7);

        return Response::text("Armed: {$data['methodLabel']} for #{$row->pull_request_number} as {$person->name}, on {$commit}, once its checks pass. The thread shows a card with Cancel. If a comment, review or commit comes in first, or a check fails, Yak stops and asks {$person->name}. Tell them, in one sentence.");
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

        return $rows->first() ?? throw new ToolRefused('This thread has no open pull request' . (is_string($repo) && $repo !== '' ? " in {$repo}" : '') . '. Yak opens it after your turn ends; ask the person to ask again then, or merge from the pull request menu.');
    }
}
