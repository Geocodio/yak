<?php

namespace App\Mcp\Tools;

use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\AskToFix;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('fix_ci')]
#[Description('Ask Yak to fix the failing CI or the merge conflicts of a thread\'s pull request. Name the repository when the thread changes more than one. Yak starts a turn that fixes it; a repeat while that is queued changes nothing.')]
class FixCi extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'thread' => $schema->string()->required(),
            'repo' => $schema->string(),
        ];
    }

    public function __construct(private readonly AskToFix $askToFix) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $caller->requirePerson();
        $target = ThreadTarget::drive($caller, (string) $request->get('thread', ''));

        $repo = $request->get('repo');
        $rows = ThreadRepository::query()->where('thread_id', $target->id)->get()->filter(fn (ThreadRepository $row): bool => $row->isChangesRepo() && $row->hasOpenPullRequest());

        if (is_string($repo) && $repo !== '') {
            $rows = $rows->where('repo', $repo);
        }

        if ($rows->count() > 1) {
            throw new ToolRefused('That thread changes more than one repository. Pass repo with one of: ' . $rows->pluck('repo')->implode(', ') . '.');
        }

        $row = $rows->first() ?? throw new ToolRefused('That thread has no open pull request for that repository.');

        $hasConflicts = $row->pull_request_mergeable_state === 'dirty';
        ToolAttribution::around($caller, $target, fn () => $this->askToFix->request($target, $row->id, $caller->person));

        return Response::text('Queued. Yak starts a turn that fixes the ' . ($hasConflicts ? 'merge conflicts' : 'CI') . " of {$row->repo}.");
    }
}
