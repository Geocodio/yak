<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Services\Threads\Reviews\ReviewAddressItems;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('queue_review_reply')]
#[Description('Write the reply to a review item. A reply on Yak\'s own review thread posts on its own after your push. A reply to a teammate is shown on the thread page as "ready to post", where a person can edit it and post it as the Yak app. Keep it short and specific: what changed, or why it stays as it is.')]
class QueueReviewReply extends ReviewTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'item' => $schema->string()->required(),
            'body' => $schema->string()->required(),
        ];
    }

    public function __construct(private readonly ReviewAddressItems $items) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $item = $this->items->queueReply($caller->requireThread($this->name()), (string) $request->get('item'), (string) $request->get('body'));

        return Response::text($item->isFromTeammate() ? "The reply to {$item->author_login} waits for a person to post it." : 'The reply posts after your push, when you call request_follow_up_review.');
    }
}
