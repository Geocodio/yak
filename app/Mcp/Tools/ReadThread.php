<?php

namespace App\Mcp\Tools;

use App\Mcp\ThreadTarget;
use App\Mcp\ThreadText;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\PendingSteeringMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Services\Stacks\StackListing;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('read_thread')]
#[Description('Read one thread that find_threads returned or the person named: its summary, its messages or its errors, cut at 32 KB. Read only. A private thread cannot be read unless everybody who sees this thread can also see it; then you get a short sentence instead.')]
class ReadThread extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'thread' => $schema->string()->required(),
            'part' => $schema->string()->enum(['summary', 'messages', 'errors']),
        ];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $reference = $request->get('thread');

        try {
            $target = ThreadTarget::read($caller, is_string($reference) ? $reference : '');
        } catch (ToolRefused $refusal) {
            return Response::text(ThreadText::answer($refusal->getMessage()));
        }

        $text = match ($request->get('part') ?? 'summary') {
            'messages' => $this->messages($target),
            'errors' => $this->errors($target),
            default => $this->summary($target),
        };

        return Response::text(ThreadText::answer($text, $target, $caller->thread));
    }

    private function summary(Thread $thread): string
    {
        $pullRequests = ThreadText::pullRequests($thread);

        return implode("\n", array_filter([
            'Title: ' . ThreadText::oneLine($thread->title !== '' ? $thread->title : $thread->name),
            'State: ' . StackListing::state($thread),
            'Repository: ' . ($thread->repo ?? 'none'),
            $thread->branch !== null ? 'Branch: ' . $thread->branch : null,
            $pullRequests !== '' ? 'Pull requests: ' . $pullRequests : null,
            $thread->current_step !== null ? 'Now: ' . ThreadText::oneLine($thread->current_step) : null,
            $thread->result_summary !== null ? "Result:\n" . Str::limit($thread->result_summary, 4000) : null,
            $this->apiRequests($thread),
        ]));
    }

    /** The kept API requests with the status of their latest answer; never a body. */
    private function apiRequests(Thread $thread): ?string
    {
        $lines = [];

        foreach ($thread->apiRequests()->with('latestResponse')->latest('id')->limit(20)->get() as $request) {
            $response = $request->latestResponse;

            if ($response !== null) {
                $status = $response->status === null ? $response->state->value : (string) $response->status;
                $lines[] = ThreadText::oneLine($request->name) . ' | ' . $response->method . ' ' . ThreadText::oneLine($response->path) . ' | ' . $status . ($response->expected_status === null ? '' : ", expected {$response->expected_status}");
            }
        }

        return $lines === [] ? null : "API requests:\n" . implode("\n", $lines);
    }

    private function messages(Thread $thread): string
    {
        $rows = ThreadTurnMessage::query()->whereHas('taskRun', fn ($runs) => $runs->where('thread_id', $thread->id))
            ->where('text', '!=', '')->with('taskRun.driver')->latest('id')->limit(30)->get()->reverse();

        $lines = $rows->map(fn (ThreadTurnMessage $row): string => (in_array($row->source, PendingSteeringMessage::INTERNAL_SOURCES, true) ? 'Yak' : $row->author_name ?? $row->taskRun?->driver->name ?? 'Somebody') . ': ' . Str::limit((string) $row->text, 1000));

        return $lines->isEmpty() ? 'No messages.' : $lines->implode("\n\n");
    }

    private function errors(Thread $thread): string
    {
        $lines = [];

        if ($thread->blocked_reason !== null) {
            $lines[] = 'Blocked: ' . $thread->blocked_reason->value;
        }

        TaskRun::query()->where('thread_id', $thread->id)->whereNotNull('error_message')->latest('id')->limit(5)->get()
            ->each(function (TaskRun $run) use (&$lines): void {
                $lines[] = ($run->error_subtype ?? 'error') . ': ' . Str::limit((string) $run->error_message, 1000);
            });

        return $lines === [] ? 'No errors.' : implode("\n", $lines);
    }
}
