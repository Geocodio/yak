<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_details')]
#[Description('This thread works in a public repo, so private repositories, connections and other threads are off. When you need information from one of them, ask the person with this tool: source says where the information lives, needed says what you need from it. The person sees the request and answers in this thread. Then end your reply.')]
class RequestDetails extends ThreadOnlyTool
{
    public function hiddenIn(Thread $thread): bool
    {
        return ! $thread->hasPublicRepoLimits();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Where the information lives, in a few words.')->required(),
            'needed' => $schema->string()->description('What you need from it.')->required(),
        ];
    }
}
