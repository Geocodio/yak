<?php

namespace App\Mcp\Tools;

use App\Mcp\ThreadTarget;
use App\Mcp\ToolAttribution;
use App\Mcp\ToolCaller;
use App\Services\Threads\Preview\ThreadPreviewRestore;
use App\Services\Threads\Preview\ThreadPreviewStatus;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_preview')]
#[Description('Ask Yak to bring up the preview of a thread. It wakes or restores the sandbox in the background and answers where the preview stands, with its address once it is ready. Ask again to see progress.')]
class RequestPreview extends YakTool
{
    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['thread' => $schema->string()->required()];
    }

    public function __construct(
        private readonly ThreadPreviewStatus $status,
        private readonly ThreadPreviewWaker $waker,
        private readonly ThreadPreviewRestore $restore,
    ) {}

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $caller->requirePerson();
        $target = ThreadTarget::view($caller, (string) $request->get('thread', ''));

        if ($this->status->state($target) === 'destroyed') {
            $target = ThreadTarget::drive($caller, $target->public_id);
            $isStarted = $this->restore->begin($target);
            ToolAttribution::record($caller, $target, 'preview.requested');

            return Response::text($isStarted ? 'The sandbox is gone. Yak is restoring it in the background. Ask again to see progress.' : 'Yak is already restoring this sandbox. Ask again to see progress.');
        }

        $outcome = $this->waker->requestWake($target);
        ToolAttribution::record($caller, $target, 'preview.requested');

        return Response::text(match ($outcome->state) {
            'ready' => 'The preview is ready' . (($url = $this->status->for($target)['url']) !== null ? ": {$url}" : '.'),
            'waking', 'waiting_for_slot' => 'Yak is waking the sandbox and starting the dev server. Ask again to see progress.',
            'failing' => 'The dev server did not start' . ($outcome->error !== null ? ": {$outcome->error}" : '.'),
            'no_manifest' => 'This repository has no preview setup yet.',
            'closed' => 'This thread is closed.',
            'local_machine' => 'This thread runs on a local machine, so it has no preview.',
            default => 'The preview is not available.',
        });
    }
}
