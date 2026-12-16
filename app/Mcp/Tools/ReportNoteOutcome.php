<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('report_note_outcome')]
#[Description('Report the outcome of one pinned note from a note set.')]
class ReportNoteOutcome extends ThreadOnlyTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'note' => $schema->number()->required(),
            'outcome' => $schema->string()->enum(['done', 'not_done'])->required(),
            'summary' => $schema->string()->required(),
        ];
    }
}
