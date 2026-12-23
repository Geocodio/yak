<?php

namespace App\Mcp\Tools;

use App\Actions\RequestPullRequestReview;
use App\Jobs\Threads\RunThreadTaskActionJob;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Repository;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadActionQueue;
use App\Services\Threads\ThreadTaskActions;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_review')]
#[Description('Ask Yak to review a pull request again. Name a Yak thread that has a pull request, or a repository and a pull request number. The review runs in the background; ask again later to see it on the thread.')]
class RequestReview extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'thread' => $schema->string(),
            'repo' => $schema->string(),
            'pr' => $schema->integer(),
        ];
    }

    public function __construct(
        private readonly ThreadTaskActions $actions,
        private readonly ThreadActionQueue $queue,
        private readonly RequestPullRequestReview $requestReview,
    ) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $person = $caller->requirePerson();
        $reference = $request->get('thread');
        $slug = $request->get('repo');
        $number = $request->get('pr');
        $hasThread = is_string($reference) && $reference !== '';
        $hasPullRequest = is_string($slug) && $slug !== '' && $number !== null;

        if ($hasThread === $hasPullRequest) {
            throw new ToolRefused('Name either a thread, or a repo and a pr number, not both and not neither.');
        }

        if ($hasThread) {
            $target = ThreadTarget::drive($caller, $reference);

            $this->actions->guardRequestReview($target);
            $run = $this->queue->taskAction($target, $person, 'task.request-review', RunThreadTaskActionJob::REQUEST_REVIEW);
            if ($run->wasRecentlyCreated) {
                ToolAttribution::record($caller, $target, 'review.requested');
            }

            return Response::text($run->wasRecentlyCreated ? 'Queued. Yak reads the pull request and starts the review.' : 'A review of that pull request is already queued.');
        }

        if (! is_int($number) && ! (is_string($number) && ctype_digit($number)) || (int) $number < 1 || (int) $number > 2147483647) {
            throw new ToolRefused('pr must be a whole number of 1 or more.');
        }

        $repository = Repository::findBySlugOrAlias($slug);

        // A repository that the person cannot open on GitHub answers like one that does not exist.
        if ($repository?->is_active !== true || ! app(RepositoryPeople::class)->canSee($person, $repository)) {
            throw new ToolRefused("Yak does not know {$slug}. Add the repository first, or check the name.");
        }

        $run = ($this->requestReview)($repository, (int) $number, $person);

        return Response::text($run->wasRecentlyCreated ? "Queued. Yak reads pull request #{$number} and starts the review." : 'A review of that pull request is already queued.');
    }
}
