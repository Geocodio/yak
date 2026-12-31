<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('add_to_project')]
#[Description('Give one file of your shared folder to the other threads of the project that this thread is in. Call it when the file helps them too, such as a design, a plan or findings, and again after you change a file that came from the project. The conversation says so, and a person can take the file out.')]
class AddToProject extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['file' => $schema->string()->description('The exact name of the file in your shared folder.')->required()];
    }
}
