<?php

namespace App\Services\Threads;

use App\DataTransferObjects\SandboxReference;
use App\Enums\RunnerState;
use App\Enums\ThreadKind;
use App\Mcp\YakToolCatalog;
use App\Models\ClaudeAccount;
use App\Models\Thread;
use App\Prompts\ProjectRules;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Connections\ThreadConnections;
use App\Services\IncusSandboxManager;
use App\Services\Plugins\SandboxPluginBundle;
use App\Services\Sandboxes\SandboxServers;
use App\Services\Settings\WritingStyles;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\Repos\ThreadRepositoryPrompt;
use App\Services\Threads\Secrets\SandboxSecrets;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes runner commands to a thread's broker channel. The channel carries the
 * thread's auth proxy placeholder, never a credential: the proxy swaps the
 * real token in on the host.
 */
class ThreadCommands
{
    private const SANDBOX_USER_ID = 1001;

    public const WORKING_DIRECTORY = '/workspace';

    /**
     * Wakeup and cron tools outlive the turn. The built-in task lists are denied because a person sees only the steps of
     * `update_steps`. The plan mode tools always reach the permission callback, which no classifier re-judges, so in auto
     * mode they could only be held; Yak plans through its own tools.
     */
    private const DISALLOWED_TOOLS = ['ScheduleWakeup', 'CronCreate', 'CronDelete', 'CronList', 'TodoWrite', 'TaskCreate', 'TaskUpdate', 'TaskGet', 'TaskList', 'EnterPlanMode', 'ExitPlanMode'];

    public function __construct(
        private readonly BrokerStreams $streams,
        private readonly SandboxManager $sandbox,
        private readonly AuthProxyPlaceholders $placeholders,
        private readonly ClaudeModelCatalog $models,
        private readonly RunnerDelivery $runnerDelivery,
    ) {}

    public function channel(Thread $thread): string
    {
        return ThreadChannel::for($thread);
    }

    /**
     * A research child looking at another repository runs inside its parent's sandbox, so that
     * repository's project and local settings (hooks, MCP servers) must never load.
     *
     * @return list<string>
     */
    private function settingSourcesFor(Thread $thread): array
    {
        if ($thread->kind === ThreadKind::Research && $thread->sharesParentSandbox() && $thread->repo !== $thread->parent?->repo) {
            return ['user'];
        }

        return ['user', 'project', 'local'];
    }

    /**
     * Starts the thread's runner. A sandbox whose runner bundle is broken, or whose server does not answer, gets
     * no start: the thread is left without a runner and due for RunnerRecovery, whose next start tries again.
     */
    public function startRunner(Thread $thread, ClaudeAccount $account, ?string $resumeSessionId, string $appendSystemPrompt, ?string $workingDirectory = null): void
    {
        $workingDirectory ??= self::WORKING_DIRECTORY;

        if ($thread->sandbox_container !== null && (! app(SandboxServers::class)->isReachable($thread->sandboxServer()) || ! $this->runnerDelivery->ensure((string) SandboxReference::of($thread)))) {
            $thread->forceFill(['runner_state' => RunnerState::None, 'runner_restart_at' => now()])->save();

            return;
        }

        // A sandbox that started again in the middle of a turn has lost the keys it held in memory.
        app(SandboxSecrets::class)->ensure($thread);

        // Recorded before the placeholder exists: the driver revokes the thread's placeholder when the runner it counts on
        // ends, and the exit of the runner this one replaces can still be on its way.
        $this->register($thread);
        $thread->forceFill(['runner_state' => RunnerState::Starting, 'runner_started_at' => now()])->save();

        try {
            $this->launch($thread, $account, $resumeSessionId, $appendSystemPrompt, $workingDirectory);
        } catch (Throwable $exception) {
            $this->placeholders->revoke($thread);
            $thread->forceFill(['runner_state' => RunnerState::None])->save();

            throw $exception;
        }
    }

    private function launch(Thread $thread, ClaudeAccount $account, ?string $resumeSessionId, string $appendSystemPrompt, string $workingDirectory): void
    {
        $plugins = $this->pluginPaths($thread);
        $placeholder = $this->placeholders->issue($thread, $account, $this->containerIp($thread));
        $connections = app(ThreadConnections::class)->startLine($thread);
        $settingSources = $this->settingSourcesFor($thread);
        // A fresh session runs on the default branch's settings again: a change accepted for the last session ends with it.
        // One accepted before the first session started is for the session that starts now.
        if ($resumeSessionId === null && $thread->fresh_session_pending && $thread->settings_accepted !== null && SettingsBaseline::owner($thread)->id === $thread->id) {
            $thread->forceFill(['settings_accepted' => null])->save();
        }

        $settingsBaseline = SettingsBaseline::forStart($thread, $workingDirectory, $settingSources);

        $this->send($thread, [
            'type' => 'start_runner',
            'container' => $thread->sandbox_container,
            'uid' => self::SANDBOX_USER_ID,
            'cwd' => $workingDirectory,
            'start' => [
                // Only a runner that holds steps and checks the settings knows this start line; an older one refuses it and exits.
                'type' => 'start_auto',
                'model' => $thread->model === null ? null : $this->models->resolve($thread->model),
                'effort' => $this->supportedEffort($thread->model, $thread->effort),
                'appendSystemPrompt' => $appendSystemPrompt,
                'permissionMode' => 'auto',
                'cwd' => $workingDirectory,
                'additionalDirectories' => ThreadRepositoryPrompt::extraDirectories($thread),
                'mcpServers' => (object) [],
                // Already gated: a public-repo thread gets connections only while its turn meets the three conditions.
                'connections' => $connections,
                'mcpConfigPath' => $thread->hasPublicRepoLimits() ? null : $this->mcpConfigPath(),
                'settingSources' => $settingSources,
                // The settings files as Yak knows them from outside the sandbox; a file that differs, now or once before, stops the session.
                'settingsBaseline' => $settingsBaseline === null ? null : (object) $settingsBaseline,
                'settingsChanged' => SettingsBaseline::changedOnce($thread),
                // The skills, commands and agents of the default branch: any other one may not start with tools or hooks it grants itself.
                'trustedSkills' => SettingsBaseline::trustedSkills($thread),
                // The writing style of the person who started the thread, like their AGENTS.md.
                'outputStyle' => app(WritingStyles::class)->forThread($thread),
                ...($plugins === [] ? [] : ['plugins' => $plugins]),
                'resume' => $resumeSessionId,
                'partial' => (bool) config('yak.threads.stream_replies'),
                'claudeConfigDir' => $thread->claude_config_dir,
                'placeholder' => $placeholder,
                'anthropicBaseUrl' => (string) config('yak.threads.auth_proxy_url'),
                'disallowedTools' => self::DISALLOWED_TOOLS,
                'yakTools' => $yakTools = app(YakToolCatalog::class)->forThread($thread),
                // A runner kept in a sandbox from before the list existed reads the hidden names instead.
                'hiddenYakTools' => array_values(array_diff(array_map(fn (string $class): string => app($class)->name(), YakToolCatalog::all()), array_column($yakTools, 'name'))),
                'passthroughEnv' => IncusSandboxManager::passthroughNames(),
                'subagents' => (bool) config('yak.threads.subagents'),
                'askUserQuestion' => (bool) config('yak.threads.ask_user_question'),
                // Only a model known to lack auto mode may run its steps without the safety check; anything else stays held.
                'allowStepsWithoutAutoMode' => ! $this->models->supportsAutoMode($thread->model),
                'forwardNestedSubagentToolCalls' => (bool) config('yak.threads.subagents_forward_nested'),
            ],
        ]);

        $thread->forceFill([
            'runner_state' => RunnerState::Starting,
            'runner_started_at' => now(),
            'runner_claude_account_id' => $account->id,
            'runner_model' => $thread->model,
            'runner_effort' => $thread->effort,
            'append_system_prompt' => $appendSystemPrompt,
            'runner_pushable_repositories' => $thread->prompt_pushable_repositories ?? [],
            'runner_connections_fingerprint' => app(ThreadConnections::class)->fingerprint($thread, $connections),
            // A session that goes on holds what its messages said of the project, which a new prompt does not take back. So it
            // keeps what it knows, and the next message tells it what changed or that the thread left.
            'runner_project_fingerprint' => $resumeSessionId !== null && $thread->runner_project_fingerprint !== null
                ? $thread->runner_project_fingerprint
                : ProjectRules::fingerprintIn($appendSystemPrompt, $thread),
        ])->save();
    }

    /**
     * The plugins the sandbox holds, after bringing it up to date with the app's enabled plugins. Empty when
     * there are none or the push failed.
     *
     * @return list<array{type: 'local', path: string}>
     */
    private function pluginPaths(Thread $thread): array
    {
        if ($thread->sandbox_container === null || ! app(IncusSandboxManager::class)->pushPlugins((string) SandboxReference::of($thread))) {
            return [];
        }

        return app(SandboxPluginBundle::class)->pluginPaths();
    }

    /**
     * The sandbox path of the pushed MCP config, or null when none is configured on the host.
     */
    private function mcpConfigPath(): ?string
    {
        $hostPath = config('yak.mcp_config_path');

        return is_string($hostPath) && $hostPath !== '' && file_exists($hostPath) ? '/home/yak/mcp-config.json' : null;
    }

    public function revokePlaceholder(Thread $thread): void
    {
        $this->placeholders->revoke($thread);
    }

    public function turn(Thread $thread, string $uuid, string $text, ?string $priority = null): void
    {
        $this->send($thread, $this->message('turn', $uuid, $text, $priority));
    }

    public function steer(Thread $thread, string $uuid, string $text, ?string $priority = null): void
    {
        $this->send($thread, $this->message('steer', $uuid, $text, $priority));
    }

    public function interrupt(Thread $thread): void
    {
        $this->send($thread, ['type' => 'interrupt']);
    }

    /**
     * Stops one agent or workflow by Claude's task id; the reply it is part of keeps going.
     */
    public function stopAgent(Thread $thread, string $taskId): void
    {
        $this->send($thread, ['type' => 'stop_agent', 'taskId' => $taskId]);
    }

    /**
     * Answers Claude's open AskUserQuestion call; `$answers` maps each question's text to its answer.
     *
     * @param  array<string, string>  $answers
     */
    public function answerQuestion(Thread $thread, string $questionId, array $answers): void
    {
        $this->send($thread, ['type' => 'answer_question', 'id' => $questionId, 'answers' => (object) $answers]);
    }

    /**
     * Refuses Claude's open AskUserQuestion call; Claude reads the message as the tool's result.
     */
    public function declineQuestion(Thread $thread, string $questionId, string $message): void
    {
        $this->send($thread, ['type' => 'decline_question', 'id' => $questionId, 'message' => $message]);
    }

    public function setModel(Thread $thread, string $model): void
    {
        $this->send($thread, ['type' => 'set_model', 'model' => $this->models->resolve($model)]);

        $thread->forceFill(['runner_model' => $model])->save();
    }

    /**
     * Switch the live runner's reasoning effort; null resets it to the model's default.
     */
    public function setEffort(Thread $thread, ?string $effort): void
    {
        $this->send($thread, ['type' => 'set_effort', 'effort' => $this->supportedEffort($thread->model, $effort)]);

        $thread->forceFill(['runner_effort' => $effort])->save();
    }

    private function supportedEffort(?string $model, ?string $effort): ?string
    {
        return $model === null ? $effort : $this->models->clampEffort($model, $effort);
    }

    public function end(Thread $thread): void
    {
        $this->send($thread, ['type' => 'end']);

        $thread->forceFill(['runner_state' => RunnerState::Stopping])->save();
    }

    public function kill(Thread $thread): void
    {
        $this->send($thread, ['type' => 'kill']);
    }

    public function toolResult(Thread $thread, string $callId, bool $isError, string $content): void
    {
        $this->send($thread, ['type' => 'tool_result', 'call_id' => $callId, 'is_error' => $isError, 'content' => $content]);
    }

    /**
     * @return array<string, mixed>
     */
    private function message(string $type, string $uuid, string $text, ?string $priority): array
    {
        return array_filter(
            ['type' => $type, 'uuid' => $uuid, 'text' => $text, 'priority' => $priority],
            fn (mixed $value): bool => $value !== null,
        );
    }

    /**
     * @param  array<string, mixed>  $command
     */
    private function send(Thread $thread, array $command): void
    {
        $this->register($thread);
        $channel = $this->channel($thread);

        // The runner's first request redeems the placeholder over another connection, which sees only committed rows.
        DB::afterCommit(fn () => $this->streams->command($channel, $command));
    }

    private function register(Thread $thread): void
    {
        // The broker numbers a new channel from 1. The thread's own numbers come from a channel that was deleted,
        // for example when the thread was closed, and would make the driver drop every line as already handled.
        if ($this->streams->register($this->channel($thread)) && $thread->runner_state === RunnerState::None) {
            // A generation starts at the clock of the broker, so the runner of a sandbox that was given up on this server
            // has a lower one than this: its late lines count as old.
            $floor = $thread->left_sandbox_servers[$thread->sandboxServer()] ?? 0;
            $thread->forceFill(['runner_generation' => $floor, 'applied_generation' => $floor, 'applied_sequence' => 0])->save();
        }
    }

    /**
     * The sandbox's bridge address, which the auth proxy binds a placeholder to.
     */
    private function containerIp(Thread $thread): string
    {
        return app(SandboxServers::class)->ownAddress(
            $thread->sandboxServer(),
            SandboxAddress::fromIpAddr($this->sandbox->exec($thread, SandboxAddress::COMMAND)->output()),
        );
    }
}
