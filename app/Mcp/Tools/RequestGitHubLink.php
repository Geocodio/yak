<?php

namespace App\Mcp\Tools;

use App\Mcp\ToolCaller;
use App\Mcp\ToolRefused;
use App\Models\Thread;
use App\Models\ThreadGitHubLinkRequest;
use App\Services\Threads\Repos\ThreadGhIdentity;
use App\Services\Threads\ThreadPageRevision;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('request_github_link')]
#[Description('Ask the person of this turn to connect their GitHub account when `gh` is read-only for them. `reason` is what you want to do on GitHub, a short lowercase phrase that completes "Yak needs your GitHub account to ..." (for example `re-run the failed lint job on #412`), at most 200 characters. The thread shows a Connect GitHub card; end your reply after the call. The thread goes on when they have connected.')]
class RequestGitHubLink extends YakTool
{
    private const int MAX_REASON = 200;

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return ['reason' => $schema->string()->required()];
    }

    public function threadOnly(): bool
    {
        return true;
    }

    protected function run(Request $request, ToolCaller $caller): Response
    {
        $thread = $caller->requireThread($this->name());
        $reason = rtrim(trim((string) preg_replace('/\s+/u', ' ', (string) $request->get('reason'))), '.');

        if ($reason === '' || mb_strlen($reason) > self::MAX_REASON) {
            throw new ToolRefused('Give the reason as a short phrase of at most ' . self::MAX_REASON . ' characters, for example "re-run the failed lint job on #412".');
        }

        // The token of an idea never writes, whoever is connected.
        if ($thread->rootThread()->is_idea) {
            throw new ToolRefused('`gh` only reads in an idea and its sub-threads, also for a person who connected GitHub. Write the text, and tell the person to post it on GitHub themselves.');
        }

        // A research sub-thread's gh reads the file of its parent's sandbox, so the parent's turn decides.
        $identity = ThreadGhIdentity::for($thread->sharesParentSandbox() ? Thread::query()->withoutGlobalScopes()->findOrFail($thread->parent_thread_id) : $thread);

        if ($identity->kind === 'person') {
            throw new ToolRefused('`gh` already writes as the person of this turn. Run the command again.');
        }

        $person = $identity->kind === 'read' ? $identity->person : null;

        if ($person === null) {
            throw new ToolRefused("Yak can't act on GitHub as the person who asked for this turn. Tell them.");
        }

        ThreadGitHubLinkRequest::query()->updateOrCreate(
            ['thread_id' => $thread->id, 'user_id' => $person->id, 'state' => 'open'],
            ['reason' => $reason, 'task_run_id' => $thread->runs()->max('id')],
        );
        ThreadPageRevision::bump($thread->id);

        return Response::text("The thread shows a Connect GitHub card for {$person->name}. Tell them, and end your reply.");
    }
}
