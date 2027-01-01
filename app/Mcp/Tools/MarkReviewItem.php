<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Models\ReviewAddressItem;
use App\Services\Threads\Reviews\ReviewAddressItems;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('mark_review_item')]
#[Description('Record what you did with a review item from review_items: fixing (you start on it), fixed (give the commit sha, and in why what you changed), wont_fix (give the reason in why), handled (already fine, say why), skipped (left open on purpose, say why) or held (the fix does not pass the tests; ask with a question step). `why` is one line a person reads on the plan card to overrule you. `reply` is the reply text for the review thread; on Yak\'s own threads and for a fix to a teammate it posts after your push; a won\'t-fix reply to a teammate waits for a person to post it. In a public repository Yak posts only a fixed sentence. Set `as_suggested` when you applied Yak\'s own suggested change exactly as written. Give `choice` only when you picked between real alternatives for the item: the label you picked, why, and the other options with a line each, so a person can pick another one.')]
class MarkReviewItem extends ReviewTool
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
            'id' => $schema->string()->required(),
            'status' => $schema->string()->enum(ReviewAddressItem::MARKS)->required(),
            'sha' => $schema->string(),
            'why' => $schema->string(),
            'reply' => $schema->string(),
            'as_suggested' => $schema->boolean(),
            'choice' => $schema->object([
                'label' => $schema->string()->required(),
                'reason' => $schema->string()->required(),
                'options' => $schema->array()->items($schema->object([
                    'label' => $schema->string()->required(),
                    'description' => $schema->string()->required(),
                ])),
            ]),
        ];
    }

    public function __construct(private readonly ReviewAddressItems $items) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $sha = $request->get('sha');
        $why = $request->get('why');
        $reply = $request->get('reply');
        $item = $this->items->mark($thread, (string) $request->get('id'), (string) $request->get('status'), is_string($sha) && $sha !== '' ? $sha : null, is_string($why) ? $why : null, $request->get('as_suggested') === true, $request->get('choice'), is_string($reply) ? $reply : null);

        if (is_string($reply) && trim($reply) !== '') {
            $this->items->queueReply($thread, $item->item_key, $reply);
        }

        $next = $item->isFromTeammate() && $item->status !== 'fixed' && is_string($reply) && trim($reply) !== '' ? ' The reply waits on the thread page for a person to post it.' : '';

        return Response::text("Marked {$item->item_key} {$item->status}.{$next}");
    }
}
