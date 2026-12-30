<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Services\Threads\Reviews\ReviewAddressItems;
use App\Services\Threads\Reviews\ReviewAddressRounds;
use App\Services\Threads\ThreadTurns;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_follow_up_review')]
#[Description('Call it once at the end of an address turn, after you pushed, for each pull request this thread holds. It posts "Fixed in <sha>" on Yak\'s review threads and on the teammates\' threads you fixed, and starts the next review. It asks no teammate to look again: a person presses that button. A won\'t-fix reply to a teammate waits for a person. Give the pushed `sha` and whether the tests passed.')]
class RequestFollowUpReview extends ReviewTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'pr' => $schema->integer()->required(),
            'sha' => $schema->string(),
            'tests_passed' => $schema->boolean(),
        ];
    }

    public function __construct(private readonly ReviewAddressItems $items, private readonly ReviewAddressRounds $rounds) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $number = $this->optionalNumber($request->get('pr')) ?? throw new ToolRefused('pr is the number of the pull request.');
        $row = $this->items->pullRequests($thread, $number)[0] ?? throw new ToolRefused("This thread does not hold #{$number}.");

        if ($row['threadId'] !== $thread->id) {
            throw new ToolRefused("A sub-thread holds #{$number}; it asks for its own follow-up review after it pushes.");
        }

        $sha = $request->get('sha');
        $testsPassed = $request->get('tests_passed');
        $round = $this->rounds->finish($thread, ThreadTurns::activeTurn($thread), $caller->person, $row, is_string($sha) && $sha !== '' ? $sha : null, is_bool($testsPassed) ? $testsPassed : null);

        return Response::text("The replies post and the next review round of #{$number} starts. End your turn.");
    }
}
