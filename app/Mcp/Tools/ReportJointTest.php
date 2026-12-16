<?php

namespace App\Mcp\Tools;

use App\Models\Thread;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('report_joint_test')]
#[Description('Report the result of the joint test of a plan, when Yak asked you to test all its pull requests together. passed is true only when the flow across the repositories worked; the summary says what you ran and, if it failed, what must change. When it failed, must_change has the key of each part that must change: exactly these parts go back to work. Do not call it for any other test.')]
class ReportJointTest extends ThreadOnlyTool
{
    public function hiddenIn(Thread $thread): bool
    {
        return $thread->isChild();
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'passed' => $schema->boolean()->required(),
            'summary' => $schema->string()->required(),
            'must_change' => $schema->array()->items($schema->string())->description('The keys of the parts that must change. Empty when no part is to blame.'),
        ];
    }
}
