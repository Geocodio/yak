<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Services\Walkthroughs\WalkthroughTurn;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_walkthrough')]
#[Description('Ask Yak to record a video walkthrough after the pull request opens. Call it once, after you commit a change that is visible in a browser. A separate turn records and the video goes into the description, so do not record one yourself. Do not call it for changes nobody can see.')]
class RequestWalkthrough extends YakTool
{
    public function loadedAtStart(): bool
    {
        return true;
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'reason' => $schema->string(),
        ];
    }

    public function __construct(private readonly WalkthroughTurn $walkthrough) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());

        if ($thread->planPart?->plan?->needs_joint_test === true) {
            return Response::text('Nothing to ask for: the main thread records one walkthrough of all parts together after the joint test.');
        }

        if ($thread->isChild() && ! $thread->opens_pull_request) {
            return Response::text('Yak records nothing here, because this sub-thread opens no pull request. Say in your result what can be seen in a browser, so that the main thread can ask for the recording.');
        }

        $this->walkthrough->request($thread);

        return Response::text('Noted. Yak opens the pull request first and then records the walkthrough in its own turn. Do not record anything now.');
    }
}
