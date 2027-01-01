<?php

namespace App\Ai\Agents;

use App\Enums\FeedbackIntent;
use App\Facades\Prompts;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Attributes\Timeout;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Reads what people wrote on a pull request: whether each comment is a request, a question or a note, and where two
 * people want different things.
 */
#[Provider('anthropic')]
#[Model('claude-sonnet-5-5')]
#[Timeout(60)]
class FeedbackReading implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return Prompts::render('agents-feedback-reading');
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'comments' => $schema->array()->items($schema->object([
                'id' => $schema->string()->required()->description('The id of the comment, exactly as given.'),
                'intent' => $schema->string()->enum(array_column(FeedbackIntent::cases(), 'value'))->required(),
            ]))->required(),
            'disagreements' => $schema->array()->items($schema->object([
                'ids' => $schema->array()->items($schema->string())->required()->description('The ids of the comments that cannot all be done.'),
            ]))->required(),
        ];
    }
}
