# Architecture

How Yak works inside. Read this page to build a mental model before you trust Yak, to debug unexpected behavior, or to change the code. For the user-facing view of threads and turns, see [Concepts](concepts.md).

## Overview

Yak is a Laravel app, a Go broker and a Node runner. The app takes work from channels and the web UI, the broker runs one Agent SDK process per thread inside an Incus sandbox, and Redis streams connect the two.

![Turn flow: a task enters through a channel, ThreadTurns takes an account slot and wakes the sandbox, the broker runs the runner, the thread driver reads its output, and the after-turn job pushes the branch and opens the PR](turn-flow.png)

| Component | Where it runs | What it does |
|---|---|---|
| Yak app | Docker container `yak` (nginx, php-fpm, queue workers, scheduler) | Dashboard, webhooks, jobs, thread state, PR creation |
| `yak:thread-drivers` | cbox-init process in the `yak` container | Reads runner output from Redis, advances turns, publishes events |
| `yak:credential-socket` | cbox-init process in the `yak` container | Hands the real credential for a placeholder to the broker |
| Reverb | cbox-init process `reverb` in the `yak` container, port 8080 | Websocket updates for the thread page |
| `yak-broker` | systemd unit on the host (Go, `broker/`) | Runs runners in sandboxes with `incus exec`, runs the auth proxy |
| Runner | Node process inside each thread sandbox (`runner/`) | Drives the Claude Agent SDK, exposes the Yak tools |
| Redis | Docker container `yak-redis` | Queues, broker streams, telemetry |
| MariaDB | Docker container `yak-mariadb` | All durable state |
| Incus | Host | Sandboxes, template snapshots, ZFS volumes, the sandbox network ACL |
| SSH jump host | systemd units `yak-jump-sshd`, `yak-wake`, `yak-termbridge` | `yak ssh` and the browser terminal, for threads and for the running copies of a review |

The wire protocol between app and broker is in `broker/PROTOCOL.md`. Operator tasks for each component are in [Operations](operations.md).

## The thread model

A **thread** is one conversation about one body of work. It owns:

- one sandbox (`yak-thread-{id}`), woken, paused, stopped and destroyed over its life;
- one runner process and one Claude **session** (the SDK conversation), stored in the session store;
- one Claude account, chosen when the thread starts. Only a person switches it (`ThreadAccountSwitch`). A turn that already runs ends on the earlier account.

Work happens in **turns**. A turn is one `task_runs` row: a prompt goes in, the runner works until it has nothing left to do, and the turn ends. Each turn has a kind (`initial`, `retry`, `follow_up`, `clarification`, `research`, `repository_event`, plus `review` (Yak's check of a pull request) and `setup`, which do not run in a thread).

Channels still create **tasks** (`tasks` table, model `YakTask`). Every task belongs to a thread and runs as one or more turns in it. The task carries the channel-facing state (see [the task state machine](#the-task-state-machine)); the turn carries the runner-facing state (`TurnState`: `pending`, `waiting_for_account`, `waiting_for_sandbox`, `running`, `completed`, `failed`, `stopped_by_guard`, `interrupted`).

A thread also has a runner state (`RunnerState`: none, starting, idle, busy, stopping) and a sandbox state (`ThreadSandboxState`: none, starting, running, paused, stopped, destroying, destroyed).

## The life of a turn

1. **Entry job.** A channel or the web UI creates a `YakTask`. A job on the `yak-claude` queue picks it up: `RunYakJob`, `RunFollowUpJob`, `RetryYakJob`, `ResearchYakJob`, `ResearchFollowUpJob` or `StartRepositoryTurnJob`. Middleware runs first: `PausesDuringDrain`, `ClaimsTaskAtomically` (one worker claims a task), `PreventBranchOverlap`, `EnsureRepoReady` and `EnsureDailyBudget`. The job then calls `startThreadTurn()` (`StartsThreadTurns`).
2. **`ThreadTurns`.** `ThreadTurns::start` creates the turn. `ClaudeAccountResolver` picks the account. `AccountConcurrency` takes one of the account's turn slots (`max_concurrent_turns`, default 16; the slot is `task_runs.account_slot_held_at`). `ThreadSandbox::ensureAwake` wakes the sandbox. If no slot is free the turn is `waiting_for_account`; if the sandbox cannot wake (capacity, or a rebuild in progress) it is `waiting_for_sandbox`. `ThreadTurns::resumeWaiting` retries waiting turns.
3. **Streams.** `ThreadTurns::dispatchTurn` writes `start_runner` and `turn` to the Redis stream `threads:{id}:in` through `RedisBrokerStreams` (the `BrokerStreams` contract). The start command carries a placeholder, never a credential.
4. **Broker and runner.** `yak-broker` reads `:in`, checks the mounted credentials file (see [Credentials](#credentials)), starts the runner in the sandbox with `incus exec`, and forwards commands to its stdin. Everything the runner prints, plus lines the broker writes itself (`broker.*`), goes to `threads:{id}:out`. The runner builds the Agent SDK options: the `claude_code` system prompt preset with Yak's text appended, `settingSources` of user, project and local (so the repo's `CLAUDE.md` loads), `permissionMode: bypassPermissions`, `resume` for an existing session, the MCP servers from the sandbox's `mcp-config.json`, and the in-process `yak` tool server.
5. **Thread drivers.** `yak:thread-drivers` (`ThreadDriversCommand`) reads `:out` for every registered channel and passes each entry to `ThreadDriver::handle`, then acknowledges it and trims the stream. A failing entry blocks only its own channel, is retried, and after three failures moves to `:dead`. `ThreadDriver` applies each line through `TurnTracker`, `ThreadEventProjector` (events table), `DeltaBatcher` and `ThreadEventPublisher` (Reverb), `RunawayGuard`, and `YakToolRouter` for tool calls. `ThreadDriver::tick` runs on every loop for timeouts.
6. **End of turn.** `TurnTracker` decides when the turn is over. It needs at least one `result` line, no open tool calls, every message of the turn settled, and no background task running, and then it waits out a grace window after the last activity (`YAK_THREADS_TURN_GRACE_SECONDS`, default 30) in case more output arrives. A result that classifies as an account failure ends the turn at once. `TurnFinisher::finish` moves the turn to `completed` or `failed` and fires `TurnCompleted` or `TurnFailed`.
7. **After-turn jobs.** `DispatchAfterTurnWork` claims `completion_dispatched_at` (so the work runs once) and queues one finisher on `yak-claude` by turn kind:

   | Turn kind | Job |
   |---|---|
   | `initial`, `clarification` | `FinishRunYakTurnJob` |
   | `follow_up` | `FinishFollowUpTurnJob` (`FinishResearchFollowUpTurnJob` for a research task) |
   | `retry` | `FinishRetryTurnJob` |
   | `research` | `FinishResearchTurnJob` |
   | `repository_event` | `FinishRepositoryTurnJob` |

   A turn stopped by the guard or interrupted by a person gets no finisher. All finishers extend `FinishThreadTurnJob`, which wakes the sandbox, works through a `SandboxShell`, and lets it pause again.
8. **Push and CI.** For a fix turn the finisher refuses to push from the default branch, runs `git push origin {branch}` in the sandbox, and sets the task to `awaiting_ci` (for a repo with no CI it goes straight on). Yak pushes, not Claude: the system prompt forbids remote git operations, with one exception: when a person in the thread explicitly asks for a push to the default branch or for a new tag, Claude does that one push from a separate worktree, when everyone who asked in the thread has write access to that repository on GitHub and no branch protection applies.
9. **CI result.** A CI webhook, `yak:poll-drone-ci` (Drone) or `yak:scan-ci` delivers the result to `ProcessCIResultJob`. `yak:timeout-ci` fails a task that waits longer than `YAK_CI_TIMEOUT_MINUTES` (default 30); for GitHub Actions it first checks whether the newest commit still has a queued or running workflow and keeps waiting up to `YAK_CI_MAX_WAIT_MINUTES` (default 180). What is known about CI belongs to the commit that GitHub has on the branch (`HasCommitChecks` on `thread_repositories`): another commit makes the answer unknown, and a result for a replaced commit is ignored (`CommitChecks`). For a commit that no task waits for, `yak:timeout-ci` reads the result from GitHub, and a commit that no workflow checks counts as green. `OpenWithoutPushCiJob` says so at once for a branch without a pull request when no workflow file of the pushed commit can start on a push to it and no other CI service reports on the default branch. Otherwise `CheckCiStartedJob` looks after `YAK_CI_START_GRACE_SECONDS` (default 180). `CheckCommitChecksStartedJob` does the same for a commit that no task waits for, except a `[skip ci]` snapshot of unfinished work. Green hands off to `CreatePullRequestJob`. Red on GitHub Actions first repeats the failed jobs once, to rule out a flaky test, except when the default branch has the same failures now: every failed test is failing there, or, where no test is named, the same job is. Such a task waits for the default branch, and so does a repository row of a thread, which starts no turn. Both wait for the default-branch jobs that hold the failure, at most 24 hours. Once those pass, the branch is updated, or its failed jobs run again when it has nothing to merge. Red otherwise starts a retry turn (`RetryYakJob`), up to `YAK_MAX_ATTEMPTS` corrections (default 2) after the first pass, on a task and on a repository row alike. In a multi-repo thread `OpenRepositoryPullRequestJob`, `RetryRepositoryCiJob` and `RefreshSiblingBlocksJob` (`app/Jobs/Threads/`) do the per-repository work.
10. **PR.** `CreatePullRequestJob` opens the PR through the GitHub App, with a body that `PullRequestBodyBuilder` assembles from marked sections. In order: the header sentence (the thread, who started it and from what, who is responsible, the branch preview), the agent's summary, the walkthrough, the screenshots, where the risk is, what to check, what changed, related pull requests and a closing line that says how to ask for a change. In a public repository the body starts with the summary instead. The header block comes after it and only says which issue the pull request closes, and the closing line also names the GitHub login of the person who started the work. Yak replaces only the sections whose `<!-- yak:name -->` markers are in the body, so edits outside them stay. GitHub strips `style` and `class`, so the layout uses only `width`, `align`, `<picture>` sources and an em space. The header image is one slim 974 pixel banner, with the taller header card as its source on narrow screens. The screenshots block holds the media rows: the walkthrough poster first, then every screenshot, two per row at 480 pixels wide, each row one paragraph so GitHub keeps its two tiles side by side. A caption is the image's `alt` and `title`. The walkthrough block then holds text only, such as the "rendering" line. The risk block holds the files changed map and, under it, the concerns the change touches with a risk label (see [Repository config](repo-config.md#risk-profileyml)), and the changes block holds only the collapsed "Changes in detail" element. `PullRequestBodyBuilder::mediaBlocks` builds the walkthrough and screenshots blocks together, and every writer of either block writes both in one update. A body opened before this layout keeps its old shape and gets no rows. Screenshots in the body link to a permanent, unguessable URL while the pull request is open, and Yak revokes those links when the pull request is merged or closed. GitHub and Linear keep their own copies of an image, so revoking the link stops new requests and does not remove those copies. Humans review and merge it.

**One-shot runs.** PR checks and repository setup have no thread. `BrokerAgentRunner` (bound to `AgentRunner`) runs them through `OneShotRuns` on the stream channel `runs:{taskRunId}`, in the job's own sandbox, on the request's account, else the routed one (`ClaudeAccountResolver::routedAccountFor`: the repository's route, the one of all repositories, the default system account). The run holds one account slot while it runs. Neither has a finisher.

**Queues.** Workers run `queue:work redis`:

| Queue | Processes | Timeout | Used for |
|---|---|---|---|
| `yak-claude`, `yak-one-shots` | 8 | 3600 s | entry jobs, after-turn jobs, setup, review, starts of running copies |
| `default` | 3 | 30 s | CI results, PR creation, notifications, webhooks |
| `yak-render` | 1 | 900 s | walkthrough renders, template copies to runner servers |
| `yak-deployments` | 2 | 900 s | branch deployments |
| `yak-scripts` | 1 | 900 s | script steps of automations |
| `yak-interactive` | 4 | 900 s | work a person waits on: preparing a message's turn, thread and repository actions, reading what people said on a pull request, skill installs, Claude account checks |
| `yak-ask` | 6 | 900 s | private conversations: handing over questions, their sandboxes and connection calls |
| `yak-poll` | 1 | 600 s | polling |

## Steering and tool calls

**Steering.** A message sent while a turn runs is stored as a `pending_steering_messages` row with a uuid. `ThreadTurns::steer` calls `SteeringDelivery::deliver`, which writes a `steer` command to `:in` when the runner is idle or busy; the runner hands it to the SDK mid-turn. `ThreadTurnMessage` tracks the uuid through the runner's lifecycle lines (sent, queued, started, completed, cancelled), and `TurnTracker` will not end the turn until every uuid has settled. If no turn is running the message stays queued and becomes the next prompt.

**Runner loss.** If the runner exits or the broker restarts mid-turn, `RunnerRecovery` restarts it with the session resumed and re-sends messages that never started. Restarts are capped per turn (`YAK_THREADS_RUNNER_RESTART_CAP`, default 3) and back off; past the cap the turn fails.

**Claude's API is down.** When Claude Code gives up on an overloaded or unreachable API, the turn stays open. `RunnerRecovery::waitForClaude` ends the runner and starts it again after 5, 10 and 20 minutes with the session resumed. These starts do not count toward the restart cap. The turn keeps its place on the account meanwhile, so the turns that go on together never exceed the limit. After the third wait the turn fails with the reason. One-shot runs do not wait: they fail at once with the same reason.

**Yak tools.** The runner exposes an MCP server named `yak`. A call becomes a `yak.tool_call` line on `:out`; `ThreadDriver` routes it through `YakToolRouter` and writes the answer back as a `tool_result` command.

| Tool | Handled by | Does |
|---|---|---|
| `spawn_thread` | `StackToolRouter` | Starts a sub-thread with its own sandbox |
| `send_message` | `SendMessage` | Messages another thread, in the stack or outside it |
| `list_threads` | `StackToolRouter` | Lists the stack |
| `add_repository` | `MultiRepoToolRouter` (`AddRepository`) | Clones another repository into the sandbox |
| `set_merge_order` | `MultiRepoToolRouter` (`MergeOrder`) | Records the order to merge the PRs |
| `propose_plan`, `update_steps`, `set_checklist`, `set_remaining_work`, `report_joint_test`, `offer_choice`, `request_walkthrough` | `PlanToolRouter` | Plans with several sub-threads, steps, the checklist, the work that is left after a merge, the joint test, a choice between two pages and the walkthrough request |
| `request_refresh` | `RefreshToolRouter` | Runs the refresh commands from `.yak/` |
| `send_api_request` | `ApiRequestToolRouter` | Sends a request to the thread's running app and answers with the stored, redacted response |
| `report_note_outcome` | `NotesToolRouter` | Records the outcome of one note of the running note set |
| `link_linear_issue` | `LinearToolRouter` | Links a Linear ticket to the thread family and brings it up to date |
| `add_to_project` | `ProjectToolRouter` | Gives a shared file to the other threads of the project |

**One catalog, two ways in.** The tools are classes in `app/Mcp/Tools`, listed in `YakToolCatalog`. A thread gets them through the runner (the list arrives in `start.yakTools`, and `YakToolRouter` runs the call). Claude Code on a computer gets the same tools from `yak mcp`, which relays JSON-RPC to `/api/cli/v1/mcp` (`YakServer`) with the device token. Threads of a public repository can find and read other threads, but do not get the other cross-thread tools.

**Who a tool acts as.** A tool does what the person behind the call could do in the dashboard, with the same service and the same checks. From a thread that person is the active requester of the thread. From a computer it is the person who signed in. With no person, the tools that steer a thread or work on its PR refuse, and the read tools show only threads that are not private. Text of another thread passes only through `ThreadReadAccess`, and a thread the caller may not read is refused whole. A tool that starts work returns the item already pending when the same work is pending. No tool pushes the default branch or deploys, and none waits on an outside API. The one tool that leads to a merge, `merge_pull_request`, only arms it: a queued job merges with the asking person's own GitHub token once CI passes (see [Armed merges](#armed-merges)). Work on another thread never waits on a sandbox start either: the tool answers from cache or queues the work and says so. Only a refresh of the calling thread itself still runs inline.

**Waiting.** `wait_for_thread` holds a call for up to 90 seconds in a thread, because the runner keeps the call open through a pending answer. From a computer a call lasts at most 10 seconds and then answers "Still running. Call wait_for_thread again", so no web worker is held for long.

## Credentials

Real credentials never enter a sandbox.

- **Placeholders.** `AuthProxyPlaceholders` issues a placeholder (`yakph-` plus 32 random bytes) bound to one subject (a thread or a run), one account and one sandbox address. Only the newest placeholder of a subject is live. It stops resolving when the container changes or the thread closes. Only its sha256 is stored.
- **Auth proxy.** The sandbox sends Anthropic requests to `http://10.100.0.1:8787`. The auth proxy inside `yak-broker` asks for the credential behind the placeholder, swaps it in, and forwards the request upstream. It caches a credential for 30 seconds.
- **Credential socket.** The broker redeems placeholders over a Unix socket served by `yak:credential-socket` (`CredentialSocketServer`). The socket is `redeem.sock` in a root-owned setgid directory shared with the broker's group, and the server checks the peer's uid with kernel credentials. `YAK_THREADS_PLACEHOLDER_STORE` defaults to `database` so placeholders stay off Redis. No secret is written to Redis.
- **Account secrets.** `claude_accounts.secret` is an encrypted column (a setup token or API key). See [Claude accounts](claude-accounts.md).
- **Fail closed.** Before starting a runner the broker reads the mounted Claude credentials file. A login that is not an allowed shared account, or a file it cannot parse, refuses the start (`broker.start_refused`, reason `credential_exposure`).
- **Inside the sandbox:** the placeholder, short-lived GitHub App tokens (`ThreadGitHubCredentials`): contents write for git, scoped to the thread's repositories; for the `gh` wrapper, a token that acts as the Yak app and reaches the thread's repositories and the private ones that everyone who sees the thread can open, with issues and pull request write and read on everything else, so it cannot push or merge, the repo's own files, and variables you list in `agent_extra_env`.
- **Connections.** A connection's token or OAuth sign-in is stored encrypted in Yak. `ConnectionCaller` calls the remote server from the app (queued as `CallConnectionJob`), on a pinned, checked address, and the sandbox gets only the answer, cut to 64 KB. The Sentry channel's stdio server is the exception: its read-only token (`sentry_sandbox_auth_token`, never the main Sentry token, which can edit alerts) is still in the sandbox's `mcp-config.json`. See [Connections](connections.md).
- **Shared keys.** A person can share a key with a thread family (`ThreadSecret`, encrypted, see [Keys and logins](keys.md)). `SandboxSecrets` writes it to `/run/yak-secrets`, which is memory, before each turn that needs it, and `bash-setup.sh` loads it into each command. A hidden key is a stand-in (`yaksec-` plus an HMAC of the key's id and the container). For its websites the sandbox gets a line in `/etc/hosts` that points at the bridge, a rule that sends port 443 there to the auth proxy port, and the broker's certificate. The broker sees a TLS handshake on that port, asks over the credential socket which keys the sandbox at that address may use on that website (`SecretLookup`, cached 5 seconds), swaps them in, dials the website itself on a public address only, and takes the keys out of the answer. For a visible key the runner takes the value out of its output. `SecretPushGuard` checks the commits before each push of Yak, and hooks in `/run/yak-secrets/hooks` check the pushes of Claude and then run the repository's own hooks. A `git` in `/run/yak-secrets/bin` tells tools that install hooks the folder of the repository, so they never write into that one.
- **Not inside the sandbox:** hidden shared keys, 1Password tokens, the Anthropic credential, the app's `.env`, the database, Redis, the GitHub App private key.

## Sandboxes

- **Templates.** `SetupYakJob` builds a repository's environment in a sandbox cloned from the base template (`yak-base`) and snapshots it as `yak-tpl-{repo}`. A new thread sandbox is an `incus copy` of that snapshot (`IncusThreadSandboxManager::create`), with CPU, memory and disk limits from `yak.sandbox`.
- **Naming.** Thread sandboxes are `yak-thread-{id}`. One-shot runs and branch deployments use their own containers.
- **Lifecycle.** `ThreadSandbox` wakes a sandbox for a turn and pauses it when idle. `yak:thread-sandboxes` (every minute) records sandboxes that stopped on their own, stops paused sandboxes after `YAK_THREADS_PAUSE_TO_STOP_MINUTES` (30), destroys stopped sandboxes after `YAK_THREADS_STOP_TO_DESTROY_HOURS` (72, hard cap `YAK_THREADS_MAX_DESTROY_AFTER_HOURS`, 168), enforces capacity, and releases threads waiting for a sandbox. A destroyed sandbox is rebuilt on the next message (`SandboxRestorer`) in steps: create sandbox, check out branch, run setup script, run refresh triggers, set up extra repositories, restore session files, prepare environment.
- **Capacity.** `SandboxCapacity` checks, in order, the person's awake share (`YAK_THREADS_PERSON_AWAKE_CAP`, 4), the global cap (`YAK_THREADS_AWAKE_CAP`, 8) and a memory floor (`YAK_THREADS_MEMORY_FLOOR_GB`, 8). When a limit is hit it stops the oldest paused, idle sandbox (after `YAK_THREADS_EVICTION_GRACE_MINUTES`, 10). A sandbox takes its place (`threads.place_taken_at`) under one host-wide lock before it starts, and that place counts as used. The personal share holds only while another person who uses fewer places waits.
- **Network ACL.** Sandboxes sit on the bridge `yak-sandbox` (10.100.0.1/24) under the ACL `yak-sandbox-acl`. Egress may reach only the bridge host on the auth proxy port (8787) plus DNS and DHCP. The ACL drops the host's public addresses and private ranges, then allows everything else. Ingress is allowed only from the bridge host. The Docker network `yak-app` gives the Yak container a fixed address that the host firewall allows.
- **Docker inside.** `security.nesting=true` gives each sandbox its own Docker daemon. Registry credentials from `docker_registries` are pushed in as `~/.docker/config.json`.
- **Datasets.** A repository can declare a dataset in `.yak/config.yml` (see [Repo config](repo-config.md)). `DatasetUpdates` runs its command (or the S3 form) in a data sandbox, one step per `AdvanceDatasetJob`, and snapshots each new version of one Incus volume. `DatasetClones` makes a copy-on-write `incus storage volume copy` of the current version and attaches it as device `data` to the thread sandbox (or preview). Only the primary repository's dataset is attached. If the clone fails the sandbox starts without it. A login reaches only the data sandbox. Sandboxes of public repositories get no data, and data downloaded with a login is also never given to them.

## Servers

The main server runs the app, the databases, a broker and sandboxes. An additional server, a runner, runs Incus, a broker and sandboxes only. A WireGuard link connects each runner to the main server: the app reaches the runner's Incus API over it with a client certificate, and the broker of the runner reaches Redis with a user of its own. A runner is trusted less than the main server. It never holds the app's secrets, the admin password of Redis, a Claude credential, the GitHub key, the session store key or the client key of the Incus API. It does hold the checked-out code of every active repository with a current template, private ones included, since it keeps a copy of each template. Such a copy of a private repository also holds what the shared setup gave its sandbox: the values of `agent_extra_env`, the MCP config and the Docker registry login. While a check runs there, its sandbox holds two GitHub tokens that end after an hour and only read. For a private repository they reach every repository of the installation that is not public. The answer of the check also comes from that machine, so a runner in the wrong hands can change what Yak posts, an approval included. The sandbox of a thread on a runner holds its conversation and the thread's GitHub tokens, which can push to its repositories, and during a turn for a person with a linked GitHub account that person's token. It also holds the shared keys that Claude can see; a hidden one stays on the main server. It gets a placeholder and reaches Claude through the auth proxy on the main server. Setup is in [Add a sandbox server](setup.md#add-a-sandbox-server).

PR checks and, per runner with `accepts_threads`, thread sandboxes are placed on runners. PR checks and repository setups are one-shot runs: a sandbox of their own, one Claude run, no thread. `SandboxPlacement` gives each one a place under the same lock as thread sandboxes and writes the server to `tasks.sandbox_host`. A check takes the least loaded runner that has a current template copy and room, else the main server, which holds at most `YAK_ONE_SHOT_PLACES` (4) checks and setups. A setup always runs on the main server. When a runner is lost, the task goes back to `pending`, does not go to that runner again and runs elsewhere. See [PR checks and setups](operations.md#pr-checks-and-setups).

A thread's server is written to `threads.sandbox_host` in the same step that takes its place. `SandboxPlacement` lists the servers that may hold the sandbox, the least full first, and `SandboxCapacity` takes the first with a free place. `ServerDrain` empties a runner, `WaitingThreadMove` moves a stopped sandbox whose server is full while a thread waits, and `LostServers` blocks the threads of a silent runner and gives up sandboxes for a rebuild. Each saves the work before it deletes a sandbox, except a rebuild, which cannot reach it. See [Sandbox servers](operations.md#sandbox-servers).

## Session store

Claude session files must outlive a sandbox, so Yak keeps them outside it. `SessionStore` writes them encrypted (`SegmentCipher`, libsodium secretbox, key `YAK_SESSION_STORE_KEY`) into `session_files`, `session_file_segments` and `session_entries`, with segment data under `YAK_THREADS_SESSION_STORE_PATH`. `SessionSync` copies appended bytes out of the sandbox with checksums and checkpoints (`/internal/session-store/{thread}/*` routes, host-only), and restores every file into a fresh sandbox's Claude config directory before the runner resumes. `yak:prune-session-store` deletes files of threads closed longer than `YAK_THREADS_SESSION_RETENTION_DAYS` (30).

Teleport uses the same store. Moving a thread to the user's computer commits the sandbox work as a WIP commit and pushes the branch (`PrepareTeleportDownJob`), syncs the session, and hands ownership to the device. Moving a local session up (`PrepareTeleportUpJob`) uploads the session into the store, then creates or resumes a thread. `Teleports` runs the state machine (`TeleportState`: open, waiting_for_turn, preparing, ready, completed, failed, cancelled, expired), `OwnershipMover` is the only code that changes the owner, and `yak:expire-teleports` expires stale ones (`YAK_TELEPORT_EXPIRY_MINUTES`, 30). While a device owns the thread, events such as CI failures queue in `held_thread_events`. See [Teleport](teleport.md).

## Realtime

`ThreadEventProjector` stores thread events and `ThreadEventPublisher` broadcasts them on the private channel `thread.{id}` through Reverb. Caddy routes `/app/*` and `/apps/*` to Reverb on 127.0.0.1:8080, and `REVERB_SCALING_ENABLED=true` publishes through Redis. The browser connects on port 443. After a reconnect it fetches the events it missed over HTTP. A thread page reads its props, its stack and its pull requests again when an event says that they changed (`ThreadShowChanged`), not on a timer, so whatever changes what the page shows must publish one. Only open pull requests are also read once a minute, because GitHub can miss a webhook. The page takes the app key from the `yak-reverb-key` meta tag, which the server writes from `REVERB_APP_KEY` when `BROADCAST_CONNECTION=reverb`, and otherwise from `VITE_REVERB_APP_KEY` in the build. With neither there is no socket and the thread page polls every 3 seconds while the tab is visible.

## Channels and drivers

Every integration lives in `app/Channels/<Name>/` (Slack, Linear, Sentry, Email, GitHub, Drone). Each folder has an entry class that implements `App\Channels\Channel`, its drivers, webhook controllers and a health check. A channel is enabled by the presence of its credentials. `ChannelRegistry` holds the channels and returns the enabled ones, and only enabled channels register routes.

The capability contracts are in `app/Channels/Contracts/`:

| Contract | Role |
|---|---|
| `InputDriver` | Parse an incoming webhook or event into a normalized task |
| `NotificationDriver` | Post status updates and results back to the source |
| `CIDriver` | Parse a build result |
| `CIBuildScanner` | Scan for finished builds (Drone polling, GitHub Actions scan) |

A channel can fill several roles. Notifications go back to the task's `source`; if that channel is disabled they fall back to a PR comment. PR checks and branch deployments use the GitHub integration directly. See [Channels](channels.md).

## The task state machine

`TaskStatus` is a fat enum (`artisan-build/fat-enums`). The enum enforces the transitions: setting an illegal status throws `InvalidStateTransition`.

| From | Can move to |
|---|---|
| `pending` | `running`, `failed`, `cancelled` |
| `running` | `pending`, `awaiting_ci`, `awaiting_clarification`, `awaiting_co_owner`, `success`, `failed`, `cancelled` |
| `awaiting_clarification` | `pending`, `running`, `expired`, `cancelled` |
| `awaiting_ci` | `awaiting_co_owner`, `success`, `retrying`, `failed`, `cancelled` |
| `retrying` | `awaiting_ci`, `awaiting_clarification`, `awaiting_co_owner`, `success`, `failed`, `cancelled` |
| `awaiting_co_owner` | `success`, `cancelled`, `expired` |
| `failed` | `pending` (dashboard Retry, start over), `retrying` (Retry on a task CI already reported on) |
| `expired` | `pending` |
| `success` | final |
| `cancelled` | final |

Active states (`TaskStatus::activeValues`) are `pending`, `running`, `awaiting_clarification`, `awaiting_ci`, `retrying` and `awaiting_co_owner`. `awaiting_clarification` never expires: a question stays open until someone answers or cancels it, with a reminder after three days. `awaiting_co_owner` holds a task whose change touches a concern and needs a second person to approve before the PR completes. Research and setup tasks go from `running` straight to `success`.

## Previews and branch deployments

There are two preview mechanisms.

- **Thread preview.** `ThreadPreviewWaker` runs the dev server inside the thread's own sandbox, reading `.yak/preview.yml` from the primary repository. Each thread gets a single-label host `t-<random10>.<hostname suffix>` (`ThreadPreviewHosts`). A request through the ingress hits `/internal/threads/preview/wake`, which answers at once and queues `WakeThreadPreviewJob` to wake the sandbox and start the dev server while the waking page polls. A closed thread, a thread on the user's computer or a destroyed sandbox is never woken by a view.
- **Branch deployment.** Every open PR on an opted-in repository gets its own Incus container cloned from the repository template, at `<repo>-<branch>.<hostname suffix>` (`DeploymentStatus`: pending, starting, running, hibernated, destroying, destroyed, failed). `DeploymentWaker` wakes a hibernated deployment on request. The `yak-deployments` queue and the `deployments:*` scheduled jobs hibernate idle deployments (`YAK_DEPLOYMENTS_IDLE_MINUTES`, 15), cap running ones (`YAK_DEPLOYMENTS_RUNNING_CAP`, 6), destroy old ones (`YAK_DEPLOYMENTS_DESTROY_DAYS`, 7) and recover stuck ones. Caddy provides wildcard TLS and forward-auth; share links are time-boxed tokens stored as hashes. Deployment state is mirrored to GitHub's Deployments API.

**Running copies of a review.** A reviewer's copy of a pull request is a branch deployment with an owner (`ReviewCopy`). `RunReviewCopyJob` starts it. `ReviewStartLimit` takes the limit of a start from the recipe of the commit and gives the job, its lock, `retryUntil` and the sweep their numbers: the job may run 58 minutes, Yak waits 48 minutes at most, and 4 starts run at once. The review page reads the start's commands and output from `deployment_logs` through `ReviewCopyOutput`, which returns only the lines after the page's cursor, to the owner of the copy, without terminal codes and secrets.

Both serve previews only. Merging a PR deploys nothing. See [Previews](previews.md).

## Armed merges

A merge that waits for CI is one `armed_merges` row: the thread that asked, the pull request row (of that thread or of another one; none when no thread holds the pull request or its thread was deleted), `repo` and `pull_request_number`, the person who armed it, the pinned head commit (or, with `after_push`, the head it waits to move from), the method and the state. `ArmedMerges` arms, cancels and moves it, and publishes the whole record to the thread as an `armed_merge` event on every change, so the conversation card and the pull request menu show the same state. A stop goes to the person who armed it through `ArmedMergeNotice`.

`CheckArmedMergeJob` makes every decision. It reads the pull request with the person's own token (`GitHubAsPerson`, which also returns the latest comments and reviews), then in order: cancels a closed or merged pull request and a merge older than 24 hours; fails when the person may not merge in the repository; pins a pull request that no thread holds to the head it finds; pins a merge that waits for a push once the head moved, or on the same head 5 minutes after a turn that ended without a push; pauses on a comment or review newer than the arming, or on a head other than the pinned one; waits while the review loop is not done; holds on failing CI, requested changes, conflicts, a branch behind its base or a draft; waits while CI runs; holds once CI is done when an approval is still required or GitHub keeps another block; and otherwise merges through `PullRequestMerger`, the code behind the Merge button, with the pinned commit. The GitHub webhook queues the job for every comment, review, CI result and push on the pull request, and `yak:armed-merges:check` queues it every minute for a merge not checked in the last two minutes, which is also the only thing that checks one that no thread holds again. Once the review loop was part of a merge, `waits_for_review` keeps it so: Yak's own comments and the commits in `review_address_rounds.pushed_shas` do not pause it, and it ends as `cancelled` with reason `ready` instead of merging a head the person has not seen. A merge with `tells_only` always ends that way. The `gh` wrapper in the sandbox still refuses `gh pr merge`: Claude merges only through `merge_pull_request`. See [Merge a pull request](threads.md#merge-a-pull-request).

## PR check engine

`RunYakReviewJob` runs a read-only check prompt scoped to a PR's diff as a one-shot run, parses the output (`ReviewOutputParser`) and posts the findings as a GitHub review through the installation token. It has its own state in `pr_reviews`, `pr_review_comments` and `pr_review_comment_reactions`, separate from the task state machine. `PollPullRequestReactionsJob` reads thumbs reactions hourly. See [Pull request checks](pr-review.md).

**The review loop.** For a pull request a thread holds, `ReviewLoop` decides the next step: a fix turn, a check by Yak, a wait, or a stop for a person. It runs only in `AdvanceReviewLoopJob`, under a lock per pull request, and starts at most one thing. A check that ended, a turn that ended, a press, an answer and a synced comment dispatch the job; `yak:review-loops:sweep` dispatches it every minute for what waits on time, and takes pull requests from before the loop one at a time. `ReviewLoop::nextStep()` reads stored data only, so pages use it too. `ReviewFixTurn` starts the turn from the head GitHub reports, and `FinishFixTurnJob` finishes it: it reads the pushed commits from GitHub, starts the next check through `FinishAddressRoundJob`, or stores why the loop stops. No other fix turn starts before that job is done. The commits it stores in `review_address_rounds.pushed_shas` are the only ones by Yak that `ReviewApprovalPolicy` lets an approval cover. `ReviewStatusData` turns the step into the one status that the pages, the notifications and the **Yak check** on GitHub show.

## Walkthrough videos

The agent can record a walkthrough of its change. It writes a `script.json` describing shots, captions and the element each shot focuses on, and two sandbox-side `yak-browser` commands turn it into footage:

- `yak-browser script` lints the script with a headless dry run and an asset preflight, so a bad script fails before any capture.
- `yak-browser shoot` drives a real browser through the script and writes `shots/*.webm`, `stills/*.png`, `screenshots/*.png` and a `manifest.json`.

`ArtifactPersister` walks that output, stores each file as an `Artifact` with a role, and dispatches one `RenderWalkthroughJob` per task on the `yak-render` queue. The job runs `video/scripts/timeline.ts` to build a timeline from the manifest and script, writes `chapters.json`, renders the `WalkthroughV3` Remotion composition, and gates the cut through `RenderQaCheck`, which samples frames and rejects blank or garbled output. After QA it derives a thumbnail and preview GIF, writes MP4 chapters and replaces the `<!-- yak:walkthrough -->` section of the PR body with the thumbnail linked to the thread's walkthrough player. `VoiceoverGenerator` adds narration when `ELEVENLABS_API_KEY` is set.

Artifact roles: `script` and `manifest` (shoot-time descriptors), `shot`, `still`, `screenshot` and `voiceover` (capture output), `chapters` (render metadata), `cut`, `thumbnail` and `preview` (finished output), and `raw` for the older single-webm path. That path (`RenderVideoJob`, the `WalkthroughV2` composition under `video/src/legacy/`) stays until no such artifacts remain; `yak:video:rerender` and `yak:video:prune` handle both. A stage that fails never blocks the PR: the walkthrough section of the PR body is emptied. See [Video walkthroughs](video-walkthroughs.md).

## Data model

MariaDB is the store. Tables, grouped:

| Group | Tables |
|---|---|
| Tasks | `tasks` (model `YakTask`), `task_runs` (turns), `task_logs`, `task_attachments`, `artifacts`, `follow_up_pending_comments`, `daily_costs`, `ai_usages` |
| Threads | `threads`, `thread_sessions`, `thread_repositories`, `thread_turn_messages`, `thread_events`, `thread_tool_calls`, `thread_restore_steps`, `thread_diffs`, `thread_diff_files`, `thread_diff_repositories`, `thread_file_edits`, `thread_views`, `thread_shares`, `pending_steering_messages` |
| Stacks | `stack_messages`, `stack_thread_messages` |
| Accounts and users | `claude_accounts`, `user_repository_settings`, `user_email_addresses`, `users` |
| Session store | `session_files`, `session_file_segments`, `session_entries` |
| Teleport and devices | `devices`, `device_authorizations`, `teleports`, `held_thread_events`, `ssh_keys`, `github_key_syncs`, `push_subscriptions` |
| Datasets | `datasets`, `dataset_updates`, `dataset_versions`, `dataset_clones`, `dataset_logins` (encrypted values) |
| Repositories | `repositories`, `repository_config_files`, `co_owner_requests` |
| Previews | `branch_deployments`, `deployment_logs`, `deployment_log_chunks`, `preview_repairs`, `preview_repair_deployments` |
| PR check | `pr_reviews`, `pr_review_comments`, `pr_review_comment_reactions` |
| Channels | `linear_oauth_connections`, `email_messages`, `github_installation_tokens` |
| Video and misc | `video_metrics`, `video_themes`, `prompts`, `prompt_versions`, `observations`, `flaky_test_claims`, `telemetry_events`, `agent_conversations`, `agent_conversation_messages` |
| Laravel | `jobs`, `job_batches`, `failed_jobs`, `cache`, `cache_locks`, `sessions`, `password_reset_tokens` |

`tasks` still enforces `UNIQUE(external_id, repo)`, so re-opening the same Sentry issue does not create a second task. Queue jobs live in Redis; the `jobs` table is only a leftover.

## Safety model

What bounds the agent:

- **The sandbox is the boundary.** Threads run Claude in auto mode (see [Held steps](threads.md#held-steps)); PR checks and setup runs use `bypassPermissions`. It can do anything inside its sandbox, and the walls are Incus system containers: own Docker daemon, own network namespace, own filesystem, own process tree.
- **Network ACL.** A sandbox cannot reach the Yak app, MariaDB, Redis or the host's other services. The only host port open to it is the auth proxy.
- **No standing credentials.** The sandbox holds a placeholder and short-lived repo-scoped GitHub tokens (see [Credentials](#credentials)).
- **No merge authority.** Yak opens PRs. Humans merge them. Keep the GitHub App out of your branch protection bypass list. Risk-based approval grants no merge authority either. When a person asks Yak to merge, `PullRequestMerger` treats a missing required approval as a blocker of its own, whatever GitHub's merge state says, because the merge runs with the person's token and an admin's token can skip the rules. Only the **Bypass and merge** button sends a bypass.
- **No production access.** Previews are the only thing Yak serves, and nothing deploys on merge.
- **Private threads.** A private thread (`ThreadVisibility::Private`) is hidden from other users; notifications and sharing check visibility (`ThreadNotificationGuard`, `ThreadAccess`).
- **Runaway guard.** `RunawayGuard` stops a turn after `YAK_MAX_TURNS` assistant turns (default 300) or `YAK_THREADS_TURN_WALL_CLOCK_MINUTES` minutes (default 240). The turn becomes `stopped_by_guard`, the thread shows "Stopped" and Continue starts a new turn. A turn has no spend budget.
- **Account slots.** `max_concurrent_turns` per account bounds parallel load.
- **Bounded retries.** `YAK_MAX_ATTEMPTS` (default 2) caps CI retries; after that a human takes over.
- **Independent CI.** The authoritative test run is real CI, not Claude's report.
- **Scope flag.** PRs over `YAK_LARGE_CHANGE_THRESHOLD` lines (default 200) get the `yak-large-change` label.
- **Dashboard auth.** Google OAuth with a required domain allowlist (`GOOGLE_OAUTH_ALLOWED_DOMAINS`). Artifacts embedded in PRs use signed URLs that expire after 7 days.

Budget settings that still exist:

| Setting | Default | Gates |
|---|---|---|
| `YAK_DAILY_BUDGET_USD` | 50 | `EnsureDailyBudget` fails new entry, setup and PR check jobs once the day's `daily_costs` total reaches it |
| `YAK_MAX_BUDGET_PER_TASK` | 5 | Passed with PR check and setup run requests and used in the failure message of a run that hit it. The runner has no budget option, so thread turns ignore it |
| `YAK_MAX_TURNS` | 300 | The runaway guard's assistant-turn limit |

Per-account usage limits are Claude's own and are covered in [Claude accounts](claude-accounts.md).

## What Yak is not

- **Not a merge bot.** It opens PRs for review and never merges on its own. It merges only when a person asks, with that person's GitHub account, once CI passes.
- **Not a production deploy tool.** It serves previews. Your own pipeline deploys.
- **Not a monitoring tool.** It reacts to Sentry alerts by opening PRs.
- **Not a cluster.** One server runs the app. Runners add room for sandboxes (see [Servers](#servers)), not a second copy of the app.
- **Not unbounded.** A turn is capped by the runaway guard, an account by its slots, the server by its awake-sandbox cap.
- **Not an editor.** Claude works in a sandbox on a branch. You steer it from the thread page, the CLI or a channel; you review its work as a PR.
