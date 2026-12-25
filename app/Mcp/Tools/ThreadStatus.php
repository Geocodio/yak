<?php

namespace App\Mcp\Tools;

use App\Enums\ThreadState;
use App\Mcp\ThreadReadAccess;
use App\Mcp\ThreadTarget;
use App\Mcp\ThreadText;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadParticipant;
use App\Services\Stacks\StackListing;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadTasks;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('thread_status')]
#[Description('Where one thread stands: its state, current step, plan with the state of each part, the question it waits on, model, cost so far and the people in it. Read only. Use the id that find_threads or list_threads returned.')]
class ThreadStatus extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['thread' => $schema->string()->required()];
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $reference = $request->get('thread');

        try {
            $target = ThreadTarget::read($caller, is_string($reference) ? $reference : '');
        } catch (ToolRefused $refusal) {
            return Response::text(ThreadText::answer($refusal->getMessage()));
        }

        return Response::text(ThreadText::answer(implode("\n", array_filter([
            'Title: ' . ThreadText::oneLine($target->title !== '' ? $target->title : $target->name),
            'State: ' . StackListing::state($target),
            $this->viewerStateLine($target, $caller),
            ...$this->taskLines($target),
            $target->current_step !== null ? 'Now: ' . ThreadText::oneLine($target->current_step) : null,
            ...$this->stepLines($target),
            ...$this->planLines($target, $caller),
            ...$this->questionLines($target),
            'Model: ' . ($target->getAttribute('runner_model') ?? 'default') . ', effort ' . ($target->runner_effort ?? $target->effort ?? 'default'),
            $this->cost($target),
            ...$this->peopleLines($target),
        ])), $target, $caller->thread));
    }

    /**
     * @return list<string>
     */
    private function taskLines(Thread $thread): array
    {
        $headTask = $thread->headTask();

        if ($thread->current_step !== null || $headTask === null) {
            return [];
        }

        return ['Task: ' . str_replace('_', ' ', $headTask->status->value)];
    }

    /**
     * @return list<string>
     */
    private function stepLines(Thread $thread): array
    {
        return array_map(fn (array $step): string => "Step ({$step['state']}): " . ThreadText::oneLine($step['title']), $thread->steps ?? []);
    }

    /**
     * @return list<string>
     */
    private function planLines(Thread $thread, ToolCaller $caller): array
    {
        $parts = $thread->plan?->parts()->with('childThread')->orderBy('position')->get() ?? collect();

        return array_values($parts->map(fn ($part): string => 'Plan part ' . $part->name . ' (' . $part->repo . ')' . match (true) {
            $part->left_out_at !== null => ': left out',
            $part->childThread === null => ': not started',
            ! ThreadReadAccess::mayRead($caller->person, $caller->thread, $part->childThread) => '',
            default => ': ' . StackListing::state($part->childThread),
        })->all());
    }

    /**
     * @return list<string>
     */
    private function questionLines(Thread $thread): array
    {
        $lines = [];

        // The round answer_question accepts: its ids are the ones to answer with.
        foreach ($thread->headTask()?->pendingClarificationQuestions() ?? [] as $question) {
            $lines[] = "Waiting on a question (id {$question->id}" . ($question->multiSelect ? ', several choices allowed' : '') . '): ' . ThreadText::oneLine($question->question);
            $lines[] = 'Choices: ' . implode(' | ', array_map(fn (array $option): string => ThreadText::oneLine($option['label']), $question->options)) . ' | or your own text';
        }

        foreach ($thread->open_questions ?? [] as $round) {
            foreach ($round['questions'] as $question) {
                $lines[] = 'Waiting on a question: ' . ThreadText::oneLine($question['text']);
                $lines[] = 'Choices: ' . ($question['options'] === [] ? 'free text' : implode(' | ', array_map(ThreadText::oneLine(...), $question['options'])));
            }
        }

        return $lines;
    }

    private function cost(Thread $thread): string
    {
        $runs = (float) TaskRun::query()->where('thread_id', $thread->id)->sum(DB::raw('cost_usd + recorded_cost_usd'));
        $api = ThreadTasks::apiSpendUsd($thread->tasks()->select('tasks.id'));

        return sprintf('Cost so far: $%.2f in runs, $%.2f in API spend', $runs, $api);
    }

    /**
     * @return list<string>
     */
    private function peopleLines(Thread $thread): array
    {
        $names = ThreadParticipant::query()->where('thread_id', $thread->id)->orderBy('position')->with('user')->get()
            ->map(fn (ThreadParticipant $participant): string => (string) $participant->user?->name)->filter()->all();

        return $names === [] ? [] : ['People: ' . implode(', ', $names)];
    }

    /** Where the thread stands for the person behind the call, as their sidebar shows it. */
    private function viewerStateLine(Thread $target, ToolCaller $caller): ?string
    {
        $row = $caller->person === null ? null : ThreadList::rowFor($caller->person, $target);

        if ($row === null) {
            return null;
        }

        $state = ThreadState::from($row['viewerState']);
        // Teammates can read the log of the calling thread, and only its owner reads the name of a computer.
        $line = $state === ThreadState::Teleported ? null : $row['stateLine'];

        return 'For you: ' . $state->label() . ($line !== null ? ' (' . ThreadText::oneLine($line) . ')' : '') . ($row['isDusty'] ? ', idle ' . $row['idleDays'] . ' days' : '');
    }
}
