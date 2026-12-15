<?php

namespace App\Mcp\Tools;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\EffortLevel;
use App\Enums\MessageDelivery;
use App\Enums\PublicTextCheckKind;
use App\Enums\StackThreadMessageKind;
use App\Exceptions\StackRuleViolation;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\PublicTextCheck;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Stacks\PublicTextChecks;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackRules;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Symfony\Component\HttpKernel\Exception\HttpException;

#[Name('send_message')]
#[Description('Send a message to another thread. In a stack, name the thread or parent. Any other thread is named by its id and is steered as you would from its page.')]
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
            'model' => $schema->string(),
            'effort' => $schema->string()->enum(array_column(EffortLevel::cases(), 'value')),
        ];
    }

    public function __construct(
        private readonly StackRules $rules,
        private readonly StackMessenger $messenger,
        private readonly HeldEvents $heldEvents,
    ) {}

    /**
     * A thread outside the stack, steered as its page does: the same checks, the same sender.
     */
    private function sendToThread(Request $request, ToolCaller $caller, string $to, string $text, ?StackRuleViolation $notInStack): Response
    {
        $person = $caller->requirePerson();

        try {
            $target = ThreadTarget::drive($caller, $to);
        } catch (ToolRefused $refusal) {
            // A name that is no thread of the stack and a thread the person may not see answer alike.
            throw $notInStack ?? $refusal;
        }

        ThreadTarget::carryFromCaller($caller, $target);

        if ($caller->thread?->hasPublicRepoLimits()) {
            throw new ToolRefused('This thread may message only the threads of its own stack.');
        }

        $model = $request->get('model');
        $effort = $request->get('effort');
        Validator::make(['message' => $text, 'model' => $model, 'effort' => $effort], [
            'message' => ['required', 'string', 'max:20000'],
            'model' => ['nullable', 'string', ClaudeModelCatalog::rule()],
            'effort' => ['nullable', Rule::enum(EffortLevel::class)],
        ])->validate();

        // Text from a thread without limits to a public thread waits for a person, as in a stack.
        if ($caller->thread !== null && app(PublicTextChecks::class)->isNeeded($caller->thread, $target)) {
            app(PublicTextChecks::class)->ask($caller->thread, $target, PublicTextCheckKind::Message, $text);

            return Response::text(PublicTextChecks::waitingSentence($target->repo));
        }

        $result = app(ThreadMessageSender::class)->send($target, $person, new ThreadMessageInput($text, $model, null, null, MessageDelivery::Steer, null, effort: $effort));
        ToolAttribution::record($caller, $target, 'message.sent');

        return Response::text($result->notice ?? 'Sent.');
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $text = trim((string) $request->get('text', ''));

        if ($text === '') {
            throw new ToolRefused('send_message needs text.');
        }

        $thread = $caller->thread;
        $to = (string) $request->get('to', '');

        $notInStack = null;

        try {
            $target = $thread === null ? null : $this->rules->resolveTarget($thread, $to);
        } catch (StackRuleViolation $notInStack) {
            $target = null;
        }

        if ($thread === null || $target === null) {
            return $this->sendToThread($request, $caller, $to, $text, $notInStack);
        }

        try {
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
