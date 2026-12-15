<?php

namespace App\Mcp\Tools;

use App\Enums\StackThreadMessageKind;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\PublicTextCheck;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackRules;
use App\Services\Teleport\HeldEvents;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Name('send_message')]
#[Description('Send a message to another thread in this project.')]
class SendMessage extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'to' => $schema->string()->required(),
            'text' => $schema->string()->required(),
        ];
    }

    public function __construct(
        private readonly StackRules $rules,
        private readonly StackMessenger $messenger,
        private readonly HeldEvents $heldEvents,
    ) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $text = trim((string) $request->get('text', ''));

        if ($text === '') {
            throw new ToolRefused('send_message needs text.');
        }

        try {
            $target = $this->rules->resolveTarget($thread, (string) $request->get('to', ''));
            $this->rules->assertMaySend($thread, $target);

            $toParent = $thread->isChild() && $target->id === $thread->parent_thread_id;

            if ($toParent && $this->heldEvents->holdChildQuestion($thread, $text)) {
                return Response::text('Sent.');
            }

            $sent = $this->messenger->send($thread, $target, $text, $toParent ? StackThreadMessageKind::Question : StackThreadMessageKind::Message);
        } catch (HttpException $busy) {
            if ($busy->getStatusCode() !== 503) {
                throw $busy;
            }

            throw new ToolRefused('Yak is busy with another change to this stack. Try again in a moment.');
        }

        return Response::text($sent instanceof PublicTextCheck ? PublicTextChecks::waitingSentence($target->repo) : 'Sent.');
    }
}
