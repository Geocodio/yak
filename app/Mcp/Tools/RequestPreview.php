<?php

namespace App\Mcp\Tools;

use App\Jobs\Threads\WakeThreadPreviewJob;
use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Thread;
use App\Services\Threads\Preview\ThreadPreviewRestore;
use App\Services\Threads\Preview\ThreadPreviewStatus;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_preview')]
#[Description('Ask Yak to bring up the preview of a thread: this thread when you leave thread out. It wakes or restores the sandbox in the background and answers where the preview stands, with its address once it is ready. Ask again to see progress.')]
class RequestPreview extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['thread' => $schema->string()->description('The id of another thread. Leave it out for this thread.')];
    }

    public function __construct(
        private readonly ThreadPreviewStatus $status,
        private readonly ThreadPreviewWaker $waker,
        private readonly ThreadPreviewRestore $restore,
    ) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $caller->requirePerson();
        $reference = $request->get('thread');
        $target = is_string($reference) && $reference !== '' && $reference !== $caller->thread?->public_id
            ? ThreadTarget::view($caller, $reference)
            : $caller->requireThread($this->name());

        if ($this->status->state($target) === 'destroyed') {
            $target = ThreadTarget::drive($caller, $target->public_id);
            $isStarted = $this->restore->begin($target);

            if ($isStarted) {
                ToolAttribution::record($caller, $target, 'preview.requested');
            }

            return Response::text($isStarted ? 'The sandbox is gone. Yak is restoring it in the background. Ask again to see progress.' : 'Yak is already restoring this sandbox. Ask again to see progress.');
        }

        $wasWakePending = $this->isWakePending($target);
        $outcome = $this->waker->requestWake($target);

        // Only the call that queues the wake is an action; asking again to see progress adds nothing.
        if (! $wasWakePending && in_array($outcome->state, ['waking', 'waiting_for_slot'], true)) {
            ToolAttribution::record($caller, $target, 'preview.requested');
        }

        return Response::text(match ($outcome->state) {
            'ready' => 'The preview is ready' . (($url = $this->status->for($target)['url']) !== null ? ": {$url}" : '.'),
            'waking', 'waiting_for_slot' => 'Yak is waking the sandbox and starting the dev server. Ask again to see progress.',
            'failing' => 'The dev server did not start' . ($outcome->error !== null && $this->mayReadOutput($caller, $target) ? ": {$outcome->error}" : '.'),
            'no_manifest' => 'This repository has no preview setup yet.',
            'closed' => 'This thread is closed.',
            'local_machine' => 'This thread runs on a local machine, so it has no preview.',
            default => 'The preview is not available.',
        });
    }

    /**
     * The dev server's output is text of the target: it goes into the caller only when the caller may read the target.
     */
    private function mayReadOutput(ToolCaller $caller, Thread $target): bool
    {
        try {
            ThreadTarget::read($caller, $target->public_id);
        } catch (ToolRefused) {
            return false;
        }

        return true;
    }

    /**
     * Whether the unique wake job of the thread is queued or running, read from the lock the queue keeps for it.
     */
    private function isWakePending(Thread $target): bool
    {
        $lock = Cache::lock(UniqueLock::getKey(new WakeThreadPreviewJob($target->id)));

        if (! $lock->get()) {
            return true;
        }

        $lock->release();

        return false;
    }
}
