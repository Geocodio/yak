# Broker, runner and Yak tool protocols

One document for both sides of the wire: the Go broker (`broker/`) and the PHP thread driver (`App\Services\Threads\Contracts\BrokerStreams`, with `RedisBrokerStreams` and `FakeBrokerStreams`). The Node runner speaks the runner protocol (section 3). Change this file in the same commit as any wire change.

## 1. Redis streams

A channel is one runner's pipe. Its name is `threads:{threadId}` for a thread, or `runs:{runId}` for a one-shot run (PR review, setup) that has no thread.

| Key | Type | Written by | Content |
|---|---|---|---|
| `broker:channels` | set | PHP | Names of the channels the broker serves. PHP adds a channel before its first command and removes it when the runner ends for good. |
| `broker:containers` | hash | broker | Channel name to the container its runner last ran in, so a restarted broker can kill leftovers. |
| `broker:alive` | key | broker | Heartbeat the app reads to tell whether the broker is up. |
| `broker:host@<server>` | key | broker | Runner servers only. JSON written every 5 s with a 30 s expiry: `at` (Unix seconds), `memory_total` and `memory_available` (bytes; available is `MemAvailable` plus the ZFS cache above its minimum), `load1`, `cpu_threads`, `pool_used` and `pool_total` (bytes of the `default` Incus pool, `null` while unknown). No reading is written when a `/proc` file is missing or odd, so a missing or old key means the server is not reachable. |
| `{channel}:in` | stream | PHP | Commands to the broker. Consumer group `broker`. |
| `{channel}:out` | stream | broker | Runner lines and broker lines. Consumer group `drivers`. |
| `{channel}:dead` | stream | PHP | Entries of `:out` that kept failing, with `entry_id`, `reason`, `failed_at` and the original fields. |
| `broker:attempts` | hash | PHP | Failed handling count per `channel|entryId`, so the retry cap survives a driver restart. |

A broker started with a server name (for example `runner-1`) appends `@runner-1` to every key in this table except `broker:attempts`, so brokers on one Redis share no key: `broker:channels@runner-1`, `broker:alive@runner-1`, `broker:containers@runner-1`, `broker:host@runner-1`, and for channel `threads:5` the streams `threads:5:in@runner-1`, `threads:5:out@runner-1` and `threads:5:dead@runner-1`. The channel name inside the set stays `threads:5`. The main server's broker has no name and no suffix. The app spells a channel of a runner server `threads:5@runner-1`; it maps that to the set `broker:channels@runner-1` with the plain member `threads:5`, and to keys such as `threads:5:in@runner-1`. The name comes from `YAK_BROKER_SERVER` (section 6).

Both sides use a Redis connection without a key prefix. Nothing secret is ever written to Redis: `start_runner` carries only the thread's placeholder, and real credentials go from the app to the auth proxy over a local Unix socket.

### Inbound entries (`{channel}:in`)

One field, `command`, holding a JSON object with a `type`:

| `type` | Fields | Effect |
|---|---|---|
| `start_runner` | `container`, `uid`, `cwd`, `start` (the runner `start` line, section 3), optional `credentials_path` | Checks the mounted credentials file, then kills this channel's previous runner, starts a new runner under `setsid` (its command line carries a `--channel <name>` marker the per-channel kill matches), writes `start` to its stdin, and increments the channel's generation. `credentials_path` is the host path of the mounted `.credentials.json`; when empty the broker uses `YAK_BROKER_CREDENTIALS_FILE`; when both are empty the check is skipped. |
| `turn` | `uuid`, `text`, optional `priority` | Writes a runner `user` line. |
| `steer` | `uuid`, `text`, optional `priority` (`next` or `now`) | Same wire effect as `turn`; the driver tracks them differently. |
| `interrupt` | none | Writes an `interrupt` line. |
| `stop_agent` | `taskId` | Writes a `stop_agent` line: stop one background agent of the runner. |
| `set_model` | `model` | Writes a `set_model` line. |
| `set_effort` | `effort` (string or null) | Writes a `set_effort` line; null resets to the model default. |
| `end` | none | Writes an `end` line: finish the current work and exit. |
| `kill` | none | Kills this channel's runner process tree with the full kill script. Other runners in the same container are untouched. |
| `tool_result` | `call_id`, `is_error`, `content` | Writes the answer to a `yak.tool_call` (section 4) to the runner's stdin. |
| `answer_question` | `id`, `answers` (object of question text to answer text) | Writes an `answer_question` line: the person's answer to an open AskUserQuestion. |
| `decline_question` | `id`, `message` | Writes a `decline_question` line: Claude reads `message` as the refused tool's result. |

A command is handled at least once after a dropped connection (the broker reads its pending entries in every round) and never twice by the same broker. The broker deletes every inbound entry after processing it, whether or not it parses. A `turn` or `steer` with no live runner produces a broker line `{"type":"broker.no_runner","uuid":"..."}` (`call_id` for a `tool_result`).

### Outbound entries (`{channel}:out`)

Fields:

- `generation`: integer, increments on every `start_runner`. When the broker starts or finds a channel it begins at the current Unix time in seconds, so a restarted broker is always ahead of the old one without reading old lines. This needs a clock that does not go back. A driver ignores lines of an older generation than the channel's current one.
- `sequence`: integer, rises with every line of the channel. It begins at the current Unix time in milliseconds, like the generation in seconds. The pair of generation and sequence only ever rises, and handling is idempotent per pair (a one-shot run has one runner, so it compares the sequence alone). While Redis is away the broker keeps retrying a line, so after an outage a line can arrive twice with the same generation and sequence, and a copy that sat in a send buffer can also arrive after newer lines; the thread driver and one-shot runs each handle a line once. Commands still waiting when the broker stops are dropped at its next start; the driver sends again what never started.
- `line`: one raw JSON line exactly as the runner wrote it, or a broker line.
- `origin`: `broker` for lines the broker wrote itself, empty for runner lines. Runner output cannot set this field.

Broker lines are objects whose `type` starts with `broker.`. Trust the `origin` field, never the line body: a runner can print a line that looks like a broker line, but it never carries `origin`.

| `type` | Fields | When |
|---|---|---|
| `broker.restarted` | none | The broker started and found this channel. |
| `broker.runner_started` | `generation` | After the `start` line was written to the new runner. |
| `broker.runner_exited` | `generation`, `exit_code` | The runner ended; `exit_code` is `-1` when it could not be started. |
| `broker.no_runner` | `uuid` or `call_id` | A `turn`, `steer` or `tool_result` found no live runner. |
| `broker.start_refused` | `reason`, `generation` | The broker refused to start the runner. No process was started and the generation still increments. `reason` is `credential_exposure` (the credentials file holds a Claude login that is not an allowed shared account, or cannot be read or parsed: fail closed; a missing file or one without `claudeAiOauth` is allowed) or `restart_cap` (more than 5 starts of this channel within 5 minutes). |
| `broker.kill_done` | `generation` | A `kill` command's script returned. |
| `broker.line_dropped` | `bytes` | A runner stdout line longer than 8 MiB was discarded without being forwarded; `bytes` is its size. Consumers log a warning and continue. |

A restarted broker first kills the leftover runners in each container, for at most 20 s and each container on its own, and then announces its channels: `broker.restarted` is its first line on each of them. The driver never trims the newest entry of `:out`. The driver acknowledges an entry only after handling it, retries a failing entry a few times, then moves it to `:dead`. Entries left pending by a crashed consumer are claimed again after 60 s. After acknowledging, the driver trims `:out` to the last `yak.threads.stream_catchup_minutes` and deletes all three keys when the runner ends for good.

## 2. PHP interface

`BrokerStreams` methods: `register`, `unregister`, `channels(prefix)`, `command(channel, array)` (returns the entry id), `read(channels, consumer, blockMilliseconds, count)` (pending entries of this consumer first, new entries only when none are pending), `ack(StreamEntry)`, `trimBefore(channel, entryId)` (drops older `:out` entries, keeps the given one), `delete(channel)`, `recordFailure(StreamEntry)`, `deadLetter(StreamEntry, reason)`. An `:out` entry that is not a JSON object with numeric generation and sequence is dead-lettered by `read` and never returned.

## 3. Runner protocol

JSON lines on the runner's stdin and stdout. The runner lives in `/opt/yak-runner/runner.mjs` and drives `@anthropic-ai/claude-agent-sdk`.

In (broker to runner):

- `start`, or `start_auto` for a thread in auto mode (a runner from before held steps does not know that type and exits with code 2, so it never runs such a turn): `model`, `effort` (optional), `appendSystemPrompt`, `permissionMode` (`bypassPermissions`), `cwd`, `additionalDirectories`, `mcpServers`, `settingSources`, `resume` (session id or null), `trustedSkills` (git blob ids of the default branch's skill, command and agent files; in auto mode any other such file may not start when its frontmatter grants tools or hooks, nor run the shell commands in its text; absent or empty trusts none), `placeholder` (the thread's auth proxy placeholder), `disallowedTools` (`ScheduleWakeup`, `CronCreate`, `CronDelete`, `CronList`), `agents` (optional, one-shot runs only: Claude Agent SDK agent definitions keyed by name, each `description`, `prompt`, `model`, `tools`, `maxTurns`, passed to the SDK as `options.agents`). The runner builds the child environment explicitly and never inherits its own: `ANTHROPIC_BASE_URL` is the auth proxy, `CLAUDE_CODE_OAUTH_TOKEN` and `YAK_PLUGIN_AUTH_TOKEN` are the placeholder (the sandbox plugin bundle hands the second to hook commands as `ANTHROPIC_AUTH_TOKEN`), `CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1`, `ANTHROPIC_API_KEY` and `ANTHROPIC_AUTH_TOKEN` are unset, `HOME=/home/yak`, `CLAUDE_CONFIG_DIR` comes from the thread, `CLAUDE_STREAM_IDLE_TIMEOUT_MS=1800000` and `CLAUDE_BYTE_STREAM_IDLE_TIMEOUT_MS=1800000`.
- `user`: `uuid`, `text`, optional `priority` (`next` or `now`). PHP assigns and stores every UUID.
- `interrupt`
- `stop_agent`: `taskId`
- `set_model`: `model`
- `set_effort`: `effort` (string or null)
- `end`: finish the current work and exit.
- `tool_result`: see section 4.
- `answer_question`: `id`, `answers`
- `decline_question`: `id`, `message`

Out (runner to broker): every SDK message as one JSON line, unchanged, plus runner lines `runner.started` (`holdsSteps` true when the runner holds steps and checks the settings; the driver replaces a live runner that never said so), `runner.interrupted` (as soon as the runner has passed an `interrupt` to the SDK), `runner.error`, `runner.exit_after_result` and `runner.done`, plus `yak.tool_call` (section 4).

`start` with `conversation: true` (channels `asks:{id}`, a person's private conversation) runs beside those of other people in one container: Claude gets no built-in tool, reads no settings, project or MCP file, keeps no transcript, and `@/path` in a message reads nothing. Only the tools of `yakTools` and `connections` may run. `appendSystemPrompt` is the whole system prompt, text is always streamed, `HOME` is `cwd`, no operator variable is passed on, and the runner sends no memory warning. `toolTimeoutMs` replaces the 120 s of section 4. `end` or the end of the process ends the session for good: it is never resumed.

Lifetime: one runner per thread, alive between turns and across pauses. It is restarted with `resume` after a sandbox stop, a broker restart or a crash. A model change between turns uses `set_model` and needs no restart. The broker kills a runner with the full kill script (every descendant, then the session); a bare process-group kill orphans the Bash tool's processes.

## 4. Yak tool protocol

The runner exposes in-process MCP tools to Claude: exactly the ones `start.yakTools` lists. Each entry is `{name, description, inputSchema, alwaysLoad}` (`inputSchema` is JSON Schema; the runner turns it into a zod shape with `z.fromJSONSchema`, and `alwaysLoad` tools are offered at the start while the others wait behind tool search). PHP builds the list per thread (`YakToolCatalog::forThread`), so a tool that has no answer in that thread is not listed. `yakTools: false` (a run without a thread) starts no Yak tools; a `start` with no `yakTools` from an older PHP does the same and the runner writes one `runner.yak_tools_missing` line. The tools need Yak's data, so the runner forwards each call to PHP:

1. The runner writes `{"type":"yak.tool_call","call_id":"<uuid>","tool":"<name>","input":{...}}` on stdout. It reaches PHP as an ordinary `:out` entry.
2. PHP answers with an inbound command `{"type":"tool_result","call_id":"<uuid>","is_error":false,"content":"<text>"}`. The broker writes it to the runner's stdin as is.
3. A call PHP never answers times out inside the runner after 120 s with an error result for Claude.

`call_id` is a fresh UUID per call. PHP handles a `yak.tool_call` once per `call_id` (the entry may be redelivered), and answers a call from a stale generation with nothing.

## 5. Credential socket

`yak:credential-socket` serves the real credential behind an auth proxy placeholder to the broker's auth proxy. The Unix socket path is `yak.threads.credential_socket` (default `/run/yak/credentials.sock`). The directory holding it is owned by root, group `yak-broker`, mode 2770 with the setgid bit, and the app refuses to bind unless it finds exactly that. The app binds under umask 0117, so the socket is 0660 in the broker group, and never chowns or chmods it by path. Every connection is also checked against `yak.threads.credential_socket_uid` (the broker system user) with the kernel's peer credentials (SCM_CREDENTIALS), so a peer with another uid gets `{"error":"forbidden"}` and nothing else.

One JSON line request, one JSON line reply:

- Request: `{"placeholder": "yakph-...", "container_ip": "172.20.0.5"}`. The request is capped at 4096 bytes.
- Reply on success: `{"kind": "setup_token"|"api_key", "secret": "...", "account_id": 12}`.
- Reply otherwise: `{"error": "unknown"}` for an unknown, revoked or expired placeholder, a container ip that is not the one the placeholder was issued for, and malformed JSON. All cases look the same on purpose. `{"error": "forbidden"}` is for a peer with the wrong uid.

The secret is never written to disk or logged. The proxy may keep a reply in memory for a short time; the proxy track owns that client and its cache.

## 6. Broker environment

| Variable | Meaning |
|---|---|
| `YAK_BROKER_REDIS_ADDR` | Redis address, default `127.0.0.1:6379`. |
| `YAK_BROKER_REDIS_USER` | Redis user name. Empty on the main server (the default user). A runner server uses its own user. |
| `YAK_BROKER_REDIS_PASSWORD` | Redis password. |
| `YAK_BROKER_SERVER` | Server name, empty on the main server. Matches `^[a-z][a-z0-9-]{0,30}$` and is never `local`; anything else is a startup error. A name makes this a runner server: every key gets the `@<name>` suffix (section 1) and no auth proxy runs. |
| `YAK_BROKER_CREDENTIALS_FILE` | Credentials file to check when a `start_runner` has no `credentials_path`. |
| `YAK_BROKER_SHARED_CLAUDE_REFRESH_SHA256` | Comma list of sha256 hex digests of the refresh tokens of the shared Yak Claude account(s) that may appear as `claudeAiOauth`. |
| `YAK_BROKER_CREDENTIAL_SOCKET` | Unix socket the auth proxy listens on, default `/var/lib/yak/credentials/redeem.sock`. |
| `YAK_BROKER_PROXY_ADDR` | TCP address the auth proxy listens on. Required on the main server (unset is a startup error) and must be empty on a runner server (set is a startup error). |
| `YAK_BROKER_PROXY_HOST_CIDRS` | Comma list of CIDRs allowed to connect besides the sandbox bridge subnet. A bad entry is a startup error. |
| `YAK_BROKER_PROXY_UPSTREAM` | Upstream base URL, default `https://api.anthropic.com`. |

## 7. Auth proxy

The port of the auth proxy speaks two protocols, because it is the only port of the host that a sandbox may reach. A connection that opens with a TLS handshake goes to the secret proxy (`secret_proxy.go`), every other one to the auth proxy below. `GET /yak-secrets/ca.pem` on the plain side returns the certificate the app makes sandboxes trust; 404 means that the secret proxy is off.

The secret proxy asks the same socket, once per website and sandbox address, and keeps the reply for 5 seconds. Requests that arrive meanwhile wait for the same reply:

    {"secret_host": "api.example.com", "container_ip": "10.100.0.9"}
    {"secrets": [{"placeholder": "yaksec-...", "value": "..."}]}
    {"error": "unknown"}

An empty list means that a key is approved for the website and pauses now: requests without a stand-in go through. `unknown` means that no key is: every request gets 403. The website is the name in the handshake; a request that names another one gets 421. The proxy never swaps a stand-in in a body, refuses (403) one in an address beside a header that signs in or beside a second one, refuses WebSockets, and answers 502 when it cannot check an answer.


The broker runs an auth proxy for the sandboxes. A sandbox's Claude process talks to the proxy with a placeholder token and never holds a real credential. The proxy asks the Yak app for the real one over a Unix socket and swaps it in.

Credential socket: path from `yak.threads.credential_socket` (default `/run/yak/credentials.sock`), inside that root-owned directory. The PHP side checks the peer credentials of every connection. One request line, one reply line, then the connection closes.

Request: `{"placeholder": "...", "container_ip": "..."}`

Reply: `{"kind": "setup_token"|"api_key", "secret": "...", "account_id": N}`, or `{"error": "unknown"}` when the placeholder is unknown, revoked or not bound to that address.

The IP binding is enforced by the app, never by the proxy. The proxy sends the TCP peer address of the incoming connection as `container_ip` and ignores `X-Forwarded-For`, `Forwarded` and every other client-supplied address header. Placeholders used for account validation are bound by the app to the Yak container's fixed address on the `yak-app` network (config `yak.threads.auth_proxy_validation_address`) and live five minutes. The check is a single-address comparison in the app; there is no CIDR list for validation.

Allowlist: `POST /v1/messages`, `POST /v1/messages/count_tokens`, and `HEAD /api/hello` (the CLI startup probe, forwarded without a credential). Every other method and path gets 404.

Header injection: the inbound `x-api-key` and `Authorization` headers are removed. A `setup_token` credential sets `Authorization: Bearer <secret>`; an `api_key` credential sets `x-api-key: <secret>`. Requests and responses stream without buffering, and status, headers and body are relayed verbatim.

Cache: credentials are cached in memory only, per placeholder and sandbox address, for 30 seconds. `AuthProxy.Revoke(placeholder)` drops a placeholder's entries and the broker calls it when a runner exits. An upstream 401 also drops the cached entry so a rotated secret is re-fetched on the next request.

Status mapping: 403 unknown or missing placeholder (never 401, which the app reads as a rejected account), 404 path not allowed, 502 upstream failure, 503 credential service down or replying garbage. Error bodies are generic and never contain the secret, the placeholder or the socket path.

Logging: every non-200 upstream response is logged with its status, safe headers and body shape (JSON key names, `error.type`, length). Body values, the secret and the placeholder are never logged.

Wiring: `NewAuthProxy(SocketCredentialSource{Path: socketPath}, upstreamURL, logger)`, then `Serve(ctx, listener)` on `YAK_BROKER_PROXY_ADDR` (`startProxy`, called from `runProxy` in `main`). The listener is wrapped in a peer filter that closes any connection whose peer is outside `YAK_BROKER_PROXY_HOST_CIDRS` and outside the subnet of the interface owning the listen IP, before HTTP runs. The peer filter keeps admitting `yak_auth_proxy_host_cidrs`; the validator's placeholder is bound by the app to the single validation address. `Serve` shuts down gracefully on `ctx.Done` (10 s drain), uses a 10 s `ReadHeaderTimeout` and has no write timeout.

## 8. Wake proxy and SSH lookup

Two small host programs let `ssh` reach a sandbox without Yak knowing the container address. Both call the Yak app over HTTPS with `Authorization: Bearer <token>`; an unset token on the Yak side answers 401 to everything.

Environment (both programs): `YAK_SSH_URL` (Yak base URL), `YAK_SSH_TOKEN_FILE` (file holding the bearer token, mode 0600, never logged). The wake proxy also reads `YAK_WAKE_TIMEOUT` (Go duration, default `90s`): how long a connection may wait for a free sandbox.

Internal endpoints (all JSON):

- `GET /internal/ssh/listeners` returns `{"listeners": [{"address": "127.18.4.17", "port": 22}]}`, one per sandbox that may be reached. The wake proxy polls it every 5 s and binds one listener per address. Addresses outside `127.0.0.0/8` are ignored. `127.16.0.0` to `127.79.255.255` are threads, `127.80.0.0` to `127.143.255.255` are the running copies of a review; the host treats both the same.
- `POST /internal/ssh/wake {"address"}` returns `{"state", "container", "message"}`. `state` is `ready` (with the container name), `waiting` (no free sandbox slot yet), `destroyed`, `closed` or `no_sandbox`. The sandbox is chosen by the listener's address, never by anything the client sends.
- `POST /internal/ssh/activity {"address"}` returns `{"state": "ok"}` and keeps the sandbox from being paused. The proxy sends it every 60 s while a connection is spliced.
- `POST /internal/ssh/authorized-keys {"fingerprint"}` returns `{"lines": ["restrict,port-forwarding,permitopen=\"127.18.4.17:22\" ssh-ed25519 AAAA..."]}`. `yak-ssh-lookup` (the jump sshd's `AuthorizedKeysCommand`) takes the fingerprint as `%f`, accepts only `^SHA256:[A-Za-z0-9+/]{43}$`, prints the lines, and prints nothing and exits 0 on any error, which means no login. It gives up after 3 s.

Plain text before the SSH banner: while a sandbox is `waiting`, the wake proxy writes `yak: waiting for a free sandbox\r\n` once, then asks again every 2 s until the timeout. RFC 4253 section 4.2 lets a server send lines that do not start with `SSH-` before its version string, so clients show them and carry on. `destroyed`, `closed`, `no_sandbox`, a timeout or an unreachable Yak write one `yak: ...` line and close.

When the state is `ready`, the proxy checks the container name against `^[a-z0-9][a-z0-9-]{0,62}$`, reads its global IPv4 address with `incus query /1.0/instances/<name>/state`, waits up to 20 s for port 22, then copies bytes both ways until either side closes.

## 9. Terminal bridge

`termbridge` (standard library only) serves `GET /terminal/ws?token=<one-time token>[&cols=N&rows=M]` on `YAK_TERMBRIDGE_LISTEN` and `GET /healthz`. It runs the real `ssh` client under a PTY with a fresh ed25519 key that never leaves a 0700 temp directory, and deletes the key when the session ends.

Environment: `YAK_SSH_URL`, `YAK_SSH_TOKEN_FILE` (as in section 8), `YAK_TERMBRIDGE_LISTEN` (default `127.0.0.1:8765`), `YAK_TERMBRIDGE_ORIGINS` (comma list, exact match against the `Origin` header), `SSH_BIN` (ssh binary, default `ssh` from `PATH`).

Gates, all before the upgrade and before any Yak call: method must be GET; the token must be 1 to 128 characters (400); `Origin` must be present and in the allowlist (403). After the upgrade the bridge generates the key and calls `POST /internal/ssh/terminal/redeem {token, public_key, origin}` with the bearer token; any non-200 closes with 4403. The answer names what the shell belongs to in `thread_id`: a positive number is a thread, a negative one is a running copy of a review. The bridge counts shells by this number and sends it back unchanged to `POST /internal/ssh/terminal/check` every 30 s; a 403 there ends the shell with 4403.

Frames: binary frames carry raw terminal bytes in both directions. Text frames from the browser are JSON control messages: `{"type":"resize","cols":N,"rows":M}` (1 to 500 each) and `{"type":"ping"}`. When ssh exits the bridge sends the text frame `{"type":"exit","code":N}` and then closes with 1000. Client frames must be masked and are capped at 64 KiB.

Close codes: 1000 normal or ssh exited, 1001 absolute lifetime (12 hours) reached or bridge stopping, 1002 protocol error (unmasked frame, bad control frame), 1003 invalid control message, 1009 frame too large, 1011 bridge could not start the session, 4403 token denied, 4408 idle (30 minutes without frames), 4429 too many sessions (4 per thread, 64 overall).

The sandbox is kept awake by the wake proxy's activity calls (section 8) while the ssh connection is open; the bridge makes no activity calls of its own.
