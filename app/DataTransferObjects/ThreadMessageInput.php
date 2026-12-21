<?php

namespace App\DataTransferObjects;

use App\Enums\MessageDelivery;
use App\Models\PendingSteeringMessage;
use App\Models\ThreadTurnMessage;
use Closure;

final readonly class ThreadMessageInput
{
    /**
     * @param  bool  $isHoldAnswer  Set only by the hold answer routes: the message answers a held step, so it reaches the running turn and may come from a person who can answer. The HTTP message request cannot set it.
     * @param  string|null  $answerUuid  The uuid of the message an answer to held steps becomes: the answered steps are bound to it, and only it passes their gate until it reaches Claude.
     * @param  bool  $isTypedReply  Set only by the two composer routes: a person typed this in the thread's message box, so a writer's text answers the open held steps. Every other sender (MCP tools, buttons, notes, review cards) waits or is refused while a step is held.
     * @param  (Closure(ThreadTurnMessage|PendingSteeringMessage): mixed)|null  $storeAttachments  Receives the ThreadTurnMessage or PendingSteeringMessage the message became.
     * @param  array{notes: list<array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'code', repo: string, path: string, side: 'old'|'new'|'file', startLine: int, endLine: int, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'shared_file', artifactId: string, fileName: string, version: int, selector: string, tag: string, quote: string, body: string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'app', path: string, selector: string, tag: string, quote: string, body: string, elementPath: ?string}|array{id: int, number: int, authorUserId: ?int, authorName: string, surface: 'api_response', responseId: string, requestName: string, method: string, path: string, status: ?int, body: string}>}|null  $noteSet  The frozen card of a note set: the message is the set, never a draft, an answer or a reply to a stopped task.
     * @param  array<string, mixed>|null  $answeredQuestions  The questions of a card and the person's answers, in the shape of ThreadBuilder::answeredQuestions(). The thread shows them in place of the text.
     */
    public function __construct(
        public string $text,
        public ?string $model,
        public ?string $intent,
        public ?string $sendKey,
        public MessageDelivery $delivery,
        public ?Closure $storeAttachments,
        public bool $acknowledgedPrivatePublish = false,
        public ?string $effort = null,
        public bool $queueWithoutRepository = false,
        public bool $hasAttachments = false,
        public ?array $noteSet = null,
        public ?array $answeredQuestions = null,
        public bool $isHoldAnswer = false,
        public bool $isTypedReply = false,
        public ?string $answerUuid = null,
    ) {}

    /**
     * The same message as the answer of a held step: a writer's typed reply that closed the open holds.
     */
    public function asHoldAnswer(string $answerUuid): self
    {
        return clone($this, ['isHoldAnswer' => true, 'answerUuid' => $answerUuid]);
    }
}
