<?php

namespace App\Ai\Agents;

use App\Facades\Prompts;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Model;
use Laravel\Ai\Attributes\Provider;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Reads the end of a finished reply and returns the questions it still asks a person.
 */
#[Provider('anthropic')]
#[Model('claude-haiku-4-5-20251001')]
class OpenQuestionsAgent implements Agent, HasStructuredOutput
{
    use Promptable;

    public function instructions(): Stringable|string
    {
        return Prompts::render('agents-open-questions');
    }

    public function schema(JsonSchema $schema): array
    {
        $question = [
            'text' => $schema->string()->required(),
            'options' => $schema->array()->items($schema->string())->required()
                ->description('Two to four short answers a person can pick.'),
        ];

        return [
            'questions' => $schema->array()->items($schema->object($question))->required()
                ->description('Zero to three questions.'),
        ];
    }
}
