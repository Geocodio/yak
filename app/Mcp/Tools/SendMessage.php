<?php

namespace App\Mcp\Tools;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\EffortLevel;
use App\Enums\MessageDelivery;
use App\Enums\StackThreadMessageKind;
use App\Exceptions\StackRuleViolation;
use App\Exceptions\ThreadActionRefused;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Thread;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\CoOwner\OutsideText;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackResultBatcher;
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

        if ($caller->thread?->hasPublicRepoLimits()) {
            $caller->requirePersonsWords('This thread works in a public repo, so it messages a thread outside its stack only when a person asks for it, and no person wrote the request of this turn. You may suggest it in your reply.');
        }

        try {
            $target = ThreadTarget::drive($caller, $to);
        } catch (ToolRefused $refusal) {
            // A name that is no thread of the stack and a thread the person may not see answer alike.
            throw $notInStack ?? $refusal;
        }

        if ($caller->thread?->is($target)) {
            throw new ToolRefused('A thread cannot message itself.');
        }

        $model = $request->get('model');
        $effort = $request->get('effort');
        Validator::make(['message' => $text, 'model' => $model, 'effort' => $effort], [
            'message' => ['required', 'string', 'max:20000'],
            'model' => ['nullable', 'string', ClaudeModelCatalog::rule()],
            'effort' => ['nullable', Rule::enum(EffortLevel::class)],
        ])->validate();

        ThreadTarget::carryFromCaller($caller, $target, $text);

        // Before the message goes out, so no push of the target slips in between.
        $marks = $caller->thread !== null && app(OutsideText::class)->started($caller->thread);
        $markedBefore = null;

        if ($marks) {
            // The call of a thread runs in one transaction, so the lock keeps the mark of another send out until this one is settled.
            $markedBefore = Thread::query()->withoutGlobalScopes()->whereKey($target->id)->lockForUpdate()->value('outside_text_at');
            $target->forceFill(['outside_text_at' => now()])->save();
        }

        $text = $caller->thread === null ? $text : StackResultBatcher::marked($caller->thread, $target, $text);

        try {
            $result = app(ThreadMessageSender::class)->send($target, $person, new ThreadMessageInput($text, $model, null, null, MessageDelivery::Steer, null, effort: $effort, source: $caller->messageSource()));
        } catch (ThreadActionRefused $refusal) {
            // The target never got the text. After any other failure it may have, so the mark stays.
            if ($marks) {
                Thread::query()->withoutGlobalScopes()->whereKey($target->id)->update(['outside_text_at' => $markedBefore]);
            }

            throw $refusal;
        }

        ToolAttribution::record($caller, $target, 'message.sent');

        // A public id also reaches a thread of the caller's own stack, whose text is not of another one.
        if ($caller->thread !== null && ! $this->rules->inSameStack($caller->thread, $target)) {
            $target->rootThread()->forceFill(['holds_text_of_another_thread' => true])->save();
        }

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

            $this->messenger->send($thread, $target, $text, $toParent ? StackThreadMessageKind::Question : StackThreadMessageKind::Message);
        } catch (HttpException $busy) {
            if ($busy->getStatusCode() !== 503) {
                throw $busy;
            }

            throw new ToolRefused('Yak is busy with another change to this stack. Try again in a moment.');
        }

        return Response::text('Sent.');
    }
}
