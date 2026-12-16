<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('offer_choice')]
#[Description('Show the person two finished designs side by side and let them pick. Make both first as shared files; path is the file name of each design. Use it only for two real alternatives that a person must look at to decide; for any other choice ask a question with options. After the call, end your reply. The pick (the first, the second, or a mix) comes back as that person\'s message.')]
class OfferChoice extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'question' => $schema->string()->required(),
            'first' => $schema->object(['title' => $schema->string()->required(), 'path' => $schema->string()->required()])->required(),
            'second' => $schema->object(['title' => $schema->string()->required(), 'path' => $schema->string()->required()])->required(),
        ];
    }
}
