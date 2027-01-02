# Operations

This page is the reference for the person who runs Yak: what runs on the host, which queues and scheduled commands keep threads moving, the settings that cap capacity, and how to deploy and back up safely. For a first install see [Setup](setup.md). For problems see [Troubleshooting](troubleshooting.md).

Commands below run on the server. Artisan commands run inside the container as `www-data`:

```bash
docker exec -u www-data yak php artisan <command>
```

## Host Components

A turn travels through these parts: a queue worker in the container starts it, the thread driver writes it to Redis, `yak-broker` runs the runner in the thread's sandbox, the runner calls Claude through the auth proxy, and the driver reads the output back. [Architecture](architecture.md) has the full request flow.

| Component | What it does | Where it runs | Service or program | Logs |
|---|---|---|---|---|
| Yak app | Dashboard, webhooks, API for the `yak` CLI. | Container `yak` (nginx and php-fpm, loopback port 8080 on the host). | Programs `nginx`, `php-fpm` | `docker logs yak` |
| Queue workers | Run jobs: turn starts, finishers, PRs, renders, previews. | Container `yak` | Programs below, see [Queues and workers](#queues-and-workers) | `/home/yak/logs/<program>.log` on the host |
| Scheduler | Runs `schedule:work`, which starts `schedule:run` every minute. | Container `yak` | Program `scheduler` | `/home/yak/logs/scheduler.log` |
| Thread drivers | Read runner output from Redis, update turns and threads, publish events, enforce timeouts and the runaway guard. | Container `yak` | Program `yak-thread-drivers` (`yak:thread-drivers`) | `/home/yak/logs/yak-thread-drivers.log`, `yak-thread-drivers-error.log` |
| `yak-broker` | Starts one runner per thread in its sandbox (`incus exec`), copies runner lines to and from Redis, and refuses to start a runner when it finds a Claude login in the shared credentials file. Allows at most 5 starts of one thread in 5 minutes. Protocol: `broker/PROTOCOL.md`. | Host | `systemd` unit `yak-broker`, user `yak-broker` (in `incus-admin`), environment in `/etc/yak/broker.env` | `journalctl -u yak-broker` |
| Auth proxy | Part of `yak-broker`. Accepts requests from sandboxes to Claude's API, swaps the `yakph-` placeholder for the real credential and forwards them. | Host, `10.100.0.1:8787` (`yak_auth_proxy_address`) | Same unit | `journalctl -u yak-broker` |
| Credential socket | The app serves placeholders to the broker over a Unix socket. No credentials are stored in Redis. | Container `yak`, socket `/var/lib/yak/credentials/redeem.sock` (directory mode 2770, group `yak-broker`, mounted at the same path inside the container) | Program `yak-credential-socket` (`yak:credential-socket`) | `/home/yak/logs/yak-credential-socket.log` |
| Runner | The Claude Agent SDK process in each thread sandbox. Reads turns on stdin, writes JSON lines on stdout. Started and killed by the broker. | Thread sandbox | Not a service | Events in the thread's stream, `broker.*` lines in the `:out` stream |
| Redis | Queues, broker streams, queue metrics, telemetry buffers. Append-only file, `noeviction`, `maxmemory` 1gb (`redis_maxmemory`), password required. | Container `yak-redis`, `127.0.0.1:6379` | Docker restart policy | `docker logs yak-redis`. Data in `/var/lib/yak/redis` (mode 0700). |
| Reverb | Websocket server for live thread updates. Caddy routes `/app/*` and `/apps/*` to it. With an empty `REVERB_APP_KEY` the thread page polls over HTTP instead. | Container `yak`, `127.0.0.1:8080` inside the container | Program `reverb` | `/home/yak/logs/reverb.log`, `reverb-error.log` |
| MariaDB | Application database. | Container `yak-mariadb`, data in `/home/yak/mariadb-data` | Docker restart policy | `docker logs yak-mariadb` |
| telemetryd | Keeps metrics, traces and logs for the System page. Reachable on the Docker network `yak`, port 4319, with the ingest and query tokens. With runner servers it also listens on `127.0.0.1:4319` and, through the link, takes their data. Disk budget `telemetryd_disk_budget` (10GiB). | Container `yak-telemetryd` | Docker restart policy | `docker logs yak-telemetryd` |
| Collector | On a runner server only: sends its host metrics and chosen service logs to telemetryd. See [Runner metrics and logs](#runner-metrics-and-logs). | Runner server | `systemd` unit `otelcol-contrib`, config `/etc/otelcol-contrib/yak.yaml` | `journalctl -u otelcol-contrib` |
| Caddy | TLS and reverse proxy to the container. Wildcard preview routing when DNS-01 is set up. | Host | `systemd` unit `caddy` | `/var/log/caddy/access.log`, `preview-access.log` |
| Incus and the sandbox network | One system container per thread (`yak-thread-<id>`) on the bridge `yak-sandbox` (`10.100.0.1/24`). The ACL `yak-sandbox-acl` lets a sandbox reach the bridge host only on the auth proxy port plus DNS and DHCP, and drops the host's own public addresses and the private ranges. The rest of the internet is open. The Yak container sits on its own Docker network `yak-app` (`172.30.0.0/29`, container at `.2`) so the auth proxy sees a fixed source address. | Host | `incus` | `incus list`, `incus info <name> --show-log` |
| SSH jump host | `sshd` on port 2222 for `ssh -J`. It only forwards TCP to sandbox addresses. Which key may reach which sandbox is decided by `yak-ssh-lookup`, an `AuthorizedKeysCommand` that asks the app. | Host, port 2222 | Unit `yak-jump-sshd`, users `yak-jump` and `yak-ssh-lookup`, config in `/etc/ssh/yak-jump` | `journalctl -u yak-jump-sshd` |
| Wake proxy | Listens per sandbox on a `127.x` address, port 22. A connection to a stopped sandbox wakes it first (`YAK_WAKE_TIMEOUT` 90s, longest session `YAK_WAKE_MAX_SESSION` 12h). | Host | Unit `yak-wake`, runs as `yak-broker` | `journalctl -u yak-wake` |
| Terminal bridge | Serves the browser terminal as a websocket on `127.0.0.1:8090`. Allowed origin: `https://yak.example.com`. | Host | Unit `yak-termbridge`, user `yak-termbridge` | `journalctl -u yak-termbridge` |

The SSH services share a secret, `YAK_SSH_INTERNAL_TOKEN` in the container, which the `yak-ssh` role writes as one token file per service under `/etc/yak/`. An empty token locks every internal SSH route.

The broker, wake proxy and terminal bridge are Go binaries built from `broker/` by the playbook. Environment variables of the broker:

| Variable | Value | Meaning |
|---|---|---|
| `YAK_BROKER_SERVER` | empty on the main server | Name of a runner server (for example `runner-1`); adds the `@<name>` suffix to every key and runs no auth proxy. |
| `YAK_BROKER_REDIS_ADDR` | `127.0.0.1:6379` | Redis address. |
| `YAK_BROKER_REDIS_USER` | empty on the main server | Redis user name; a runner server uses its own user. |
| `YAK_BROKER_REDIS_PASSWORD` | from `redis_password` | Redis password. |
| `YAK_BROKER_CREDENTIAL_SOCKET` | `/var/lib/yak/credentials/redeem.sock` | Where the broker redeems placeholders. |
| `YAK_BROKER_PROXY_ADDR` | `10.100.0.1:8787` | Auth proxy listen address. Empty on a runner server. |
| `YAK_BROKER_PROXY_HOST_CIDRS` | `172.16.0.0/12` | Source ranges the proxy treats as the Yak container. |
| `YAK_BROKER_SECRET_CA_DIR` | not set: the home folder of the user | Folder of the certificate that [hides keys](keys.md#for-operators) from Claude. |

## Runner metrics and logs

**System > Servers** shows each server, its log and its template copies. With runner servers, Health has the line "Sandbox servers".

Each runner server runs the OpenTelemetry Collector (`yak_otelcol_version` in `ansible/group_vars/yak.yml`, with the checksum of its package; change both together). It sends to telemetryd over the link, under the name of the runner and the service `yak-runner`:

- CPU, load, memory, the network of physical devices and the root filesystem, every 15 seconds.
- From the journal, at priority info and above, `incus`, `wg-quick@wg-yak` and `yak-broker`, and at priority warning and above the kernel. Only the message of a line is sent, with the repository slug cut out of template names (`yak-tpl-<slug>-r7-v3` leaves as `yak-tpl-r7-v3`). Of a broker line only its `msg`, `reason` and `error` (no `error` for a failed kill, which holds output from the sandbox), with its level. The output of runner processes, anything else the broker prints (such as a panic) and the kernel's `[UFW ...]` lines stay on the runner. Nothing of `ssh` is sent.

While the main server is away, the collector keeps up to 200 MB on disk in `/var/lib/otelcol-contrib` and sends it later. It may use 300 MB of memory and half a CPU core.

Runners write with a token of their own, derived from `telemetryd_ingest_token` and kept in `/etc/otelcol-contrib/token`. It can write and cannot read. The app's token never goes to a runner. A runner's metrics and logs are what that runner says about itself. telemetryd does not tie a token to a name, so somebody with root on a runner can write under another name, though they cannot read. Do not use this data as proof after a break-in. After a runner was taken over, remove it from the inventory, change `telemetryd_ingest_token` in the vault, which also changes the runners' token, and run the whole playbook.

While there are runners, the main server publishes telemetryd on `127.0.0.1:4319`, `yak-telemetry-link.socket` offers it on `10.90.0.1:4319`, and UFW lets only the link addresses of the runners in. All of that goes when the last runner leaves.

The collectors are set up in the last play of the playbook, so one that fails does not affect sandboxes. To run only this part: `--tags yak-runner-telemetry`.

## Queues and Workers

All queues use Redis. The workers run inside the container under cbox-init, the process manager of the [cbox base image](https://github.com/cboxdk/php-baseimages), defined per container role in `docker/cbox-init/` (`web.yaml`, `worker.yaml`, and `all.yaml` for both in one container).

| Queue | Program | Processes | Timeout | Tries | Runs |
|---|---|---|---|---|---|
| `yak-claude`, `yak-one-shots` | `yak-claude-worker` | 8 | 3600s | 3 | Turn starts, finishers after a turn; setup, PR check runs, the start of a reviewer's running copy, moves of sandboxes between servers and deletes of old sandboxes on runner servers on `yak-one-shots`. A start of a copy can run for 58 minutes, so at most 4 run at once. |
| `yak-claude` | `yak-thread-worker` | 2 | 3600s | 3 | Thread work only, so checks and setup never take every worker a thread needs. |
| `default` | `default-worker` | 3 | 30s | 3 | Webhooks, PR creation, CI results, notifications, follow-up batches. |
| `yak-render` | `yak-render-worker` | 1 | 900s | 2 | Walkthrough video renders, and copies of sandbox templates to runner servers. |
| `yak-deployments` | `yak-deployments-worker` | 2 | 900s | 3 | Branch deployments: build, wake, rebuild, destroy. Sleep and removal of running copies. Deletes of old template copies on runner servers. |
| `yak-scripts` | `yak-scripts-worker` | 1 | 900s | 1 | Script steps of automations: a sandbox, the script, its removal. The stop window lets a running script finish. |
| `yak-interactive` | `yak-interactive-worker` | 4 | 900s | 1 | Work a person waits on: preparing a message's turn, thread and repository actions (close, delete, open PR, arm approvals), reading what people said on a pull request, skill installs, Claude account checks. |
| `yak-ask` | `yak-ask-worker` | 6 | 900s | 1 | Private conversations (Ask Yak): handing over questions, and the sandboxes and connection calls they need. Apart from `yak-interactive`, so a long command there never holds up a thread. |
| `yak-poll` | `yak-poll-worker` | 1 | 600s | 1 | Polling GitHub for PR reactions. |
| `yak-api-requests` | `yak-api-requests-worker` | 4 | 360s | 1 | API requests sent from a thread. |

Every worker gets the stop signal at the same moment and finishes its current job; the signal reaches the PHP worker alone, so the processes its job started keep running until it is done. `docker exec yak cbox-init list` shows each program, its scale and its restarts.

The image can also run as two containers: `web` (nginx, php-fpm, Reverb, the scheduler, thread drivers, credential socket) and `worker` (every queue worker), with `migrate` as a one-off command before they start. With no command it runs everything, migrating first.

The workers on `yak-claude` only start and finish turns. The turn itself runs in the sandbox, so eight workers do not cap the number of live threads. The caps below do.

Queue depth, throughput and worker state show on the System page.

## PR checks and setups

Each PR check and repository setup keeps one `yak-claude-worker` until it ends. The main server runs at most 4 of them together (`YAK_ONE_SHOT_PLACES`). The others wait and start by themselves within about 30 seconds of a free place. Waiting checks have no fixed order, but a setup that waits gets the next free place before any check. At most 2 repositories are set up at once, and PR checks use the free places meanwhile. Deep checks have a limit of their own per Claude account (2 by default, see [Claude accounts](claude-accounts.md#turn-limit-per-account)).

With [runner servers](setup.md#add-a-sandbox-server), a PR check goes to the least loaded runner that has a current template of the repository and room for it, and to the main server when none has. Setups stay on the main server. **System > Servers** shows the checks that run on each runner. Threads can run there too, see [Sandbox servers](#sandbox-servers).

- **A runner is lost.** When it gives no answer for 120 seconds (`YAK_SANDBOX_SERVER_LOST_SECONDS`), the check starts again on another server. The same happens when its sandbox cannot be made or used there. A shorter gap changes nothing. A check that is already posted is not posted again. A check tries each runner at most once, and then waits for the main server. The Claude usage of a run that was cut off is spent, but the daily cost does not count it.
- **Incus on a runner does not respond.** An Incus command that reaches its time limit, or a sandbox that Incus could not make, pauses the runner for 5 minutes. It gets no new checks and no template copies, and the Servers page and Health say so. A sandbox that Incus does not delete there goes with the hourly cleanup.
- **A worker crashes.** Its check or setup holds its place until `yak:reap-orphaned-tasks` cleans it up, after 15 to 20 minutes.
- **Take a runner out of use.** [Drain it](#drain-a-server), then remove it from the inventory and run the full playbook (see [Change or remove a runner](setup.md#change-or-remove-a-runner)).

## Sandbox servers

Threads run on a [runner server](setup.md#add-a-sandbox-server) after an admin turns on **Threads** for it (**System > Servers**, then the runner). It is off for a new runner, so adding a server moves no thread.

### Where a thread runs

A new sandbox goes to the least full server that may take it. How full a server is comes from the highest of three values: used places, CPU load and used memory. Admins see each choice and its numbers under **Thread routing** on **System > Servers**. A runner may take it when all of these hold:

- **Threads** is on and the server is not draining.
- It answers, its Incus is not paused, and its sandbox disk is below the pool watermark.
- It holds a ready template copy of the thread's repository.
- The repository has no dataset. Repositories with a dataset, and threads without a repository, stay on the main server.

The server also needs a free place and free memory above the memory floor. The main server needs only these two. Repository setups, datasets, script steps of automations, branch deployments and Ask Yak stay on the main server.

A thread stays on its server while it has a sandbox there. A sub-thread that copies the sandbox of its parent (same repository) runs on the server of the parent, and a research sub-thread runs in the parent's sandbox. While that server drains, is paused or does not answer, a sub-thread with a pull request of its own starts from the template elsewhere, and any other one waits.

A stopped sandbox ties its thread to a server. When a thread waits for 2 minutes because that server is full, and another one has a free place, Yak pushes the work, deletes the sandbox and starts the thread on the other server. It keeps its place in line. Yak does not do this while the work cannot be saved, a terminal or editor is open, or the repository has no current template.

### Limits

| Limit | Where | Counts |
|---|---|---|
| Awake sandboxes of one server | The runner's page. Empty means the same as on the main server (**Settings > Limits** or `YAK_THREADS_AWAKE_CAP`). | Threads on that server |
| PR checks of one server | The runner's page. Empty means no limit. | Checks on that runner |
| Awake sandboxes per person | **Settings > Limits** or `YAK_THREADS_PERSON_AWAKE_CAP` | All servers together |
| Awake sandboxes of automation work | **Settings > Limits** or `YAK_THREADS_AWAKE_CAP_AUTOMATION` | All servers together. At least one place always stays for people. |

The per person and automation limits do not grow when you add a server. Raise them yourself to give them more of the new places. As on one server, the limit per person counts only while somebody else waits. Idle sandboxes on a server that does not answer leave both limits, because Yak cannot stop them. When that server is back, a person or automation work can have more awake sandboxes than the limit for a while. The memory floor and the pool watermark apply to each server.

### Drain a server

Drain a runner before you restart or remove it: open it under **System > Servers** and select **Drain**. No new thread or check goes there. Running turns and PR checks finish, and a thread can work in its sandbox there until Yak deletes it. Yak pushes the work of the idle sandboxes and deletes them, three at a time. A thread gets a new sandbox on another server when it continues. Files that git ignores are lost. When the page says **No sandboxes are left**, restart or remove the server. **Use again** ends the drain at any time, with the earlier settings.

The page lists the threads that keep the server from being empty, with the reason for each:

- A terminal or editor is open in it, or Yak still finishes work in it.
- Its preview is in use. Yak waits at most 30 minutes.
- It has work of a private thread that is not published. Its owner publishes it or deletes the thread.
- It has changed files that are not on a branch. They stay until the thread continues or is deleted. New files count too, files that git ignores do not. A setup script that leaves changed files in the checkout has the same effect.
- Yak could not push its work, save its conversation or delete its sandbox. Yak tries again.
- The repository is public now, so Yak does not push the work. Delete the thread when nobody needs it.

### A server that does not answer

A shorter gap than 2 minutes (`YAK_SANDBOX_SERVER_LOST_SECONDS`) changes nothing. After that, each thread that runs a turn or has a waiting message there shows **The server of this sandbox does not answer** and waits. An idle thread shows it when somebody first uses it. PR checks start again on another server. When the server is back, the threads continue by themselves.

The notice has **Rebuild on another server**, for anyone who can drive the thread. It gives up the sandbox on the silent server and builds a new one from the last saved work, or from the branch on GitHub. The notice says which, with the time. A turn that was running starts again with the same request.

A rebuild loses what exists only in the old sandbox:

- changes that were not pushed since the last saved work,
- files that git ignores, installed packages, local databases and anything else outside the branch,
- the changes of a finished turn that was not pushed yet. The thread says so and the task ends as failed.

The branch, the conversation and the shared files come back.

For a private thread with work that is not published, only its owner can rebuild, and has to confirm that the work is lost.

The thread of an automation rebuilds by itself after 10 minutes (`YAK_SANDBOX_AUTOMATION_REBUILD_SECONDS`), except when a private thread has unpublished work or still waits for its owner to confirm that Yak may publish, or when the repository became public. Both times count from when Yak itself first finds no answer, so a restart of the main server gives up no sandbox. When the old server comes back after a rebuild, Yak deletes the old sandbox and ignores its output.

A thread whose sandbox is on a silent server can be deleted, open or closed. Its sandbox goes when the server is back.

Yak asks `yak-broker` whether a runner answers. When Incus hangs there while `yak-broker` still runs, the runner does not count as lost: threads there fail to start, and the notice does not show. Restart Incus on the runner. If that does not help, run `sudo systemctl stop yak-broker` there. After 2 minutes the runner counts as lost and its threads can be rebuilt.

### Go back to one server

[Drain](#drain-a-server) every runner and wait until each says **No sandboxes are left**. Then remove them from the inventory and the vault and run the full playbook (see [Change or remove a runner](setup.md#change-or-remove-a-runner)). Turning **Threads** off is not enough: threads that have a sandbox on a runner stay there.

Before you start an older version of Yak that does not know threads on runners, no thread may wait for a server that does not answer, because the older version cannot open such a thread. Rebuild those threads first, or clear the notice in the database of the main server:

```sql
UPDATE threads SET blocked_reason = NULL, blocked_at = NULL WHERE blocked_reason = 'server_unreachable';
```

## Scheduled Commands

`schedule:work` starts `schedule:run` every minute as `www-data`, also while the previous run is still busy. The commands are defined in `routes/console.php`.

| Command | Cadence | Purpose |
|---|---|---|
| `yak:thread-sandboxes` | every minute | Sandbox lifecycle: pause woken sandboxes with no turn, stop idle paused ones, destroy old stopped ones, enforce the pool watermark and memory floor, give free places to waiting threads and queued sub-threads. |
| `yak:reap-account-slots` | every minute | Free account slots and auth proxy placeholders leaked by workers that died mid-run. |
| `yak:deliver-stack-results` | every minute | Deliver sub-thread results to their parent once every child is done or the wait window passed, and move waiting joint tests on. |
| `yak:expire-teleports` | every minute | Expire teleports with no activity. |
| `yak:poll-drone-ci` | every minute | Poll Drone for CI results. |
| `telemetry:flush` | every minute | Flush buffered telemetry to telemetryd. |
| `yak:resend-failed-github-webhooks` | every minute | Ask GitHub to send failed webhook deliveries again, at most 3 times each. GitHub never retries by itself. |
| `deployments:hibernate-idle` | every minute | Hibernate idle branch deployments. |
| `yak:reap-orphaned-tasks` | every 5 minutes | Finish tasks stuck in Running or Retrying whose worker crashed. |
| `yak:video:sweep-lost-renders` | every 10 minutes | Hand a render its dead worker held back to the queue; queue again, once, a walkthrough render no job will finish, and report it as failed if it is lost again. |
| `yak:reap-lost-pending` | every 5 minutes | Re-dispatch Pending tasks whose queued job vanished. |
| `yak:check-stack-usage` | every 5 minutes | Alert the owner of a stack that crossed its turn, hour or sub-thread mark. |
| `review-copies:sweep` | every minute | Put idle running copies of reviewers to sleep, remove unused ones, start the ones that wait for a place, and fail starts whose job was lost. |
| `review-builds:sweep` | every minute | Start the saved builds that wait for a place, remove old ones, and fail builds whose job was lost. |
| `review-builds:nightly` | daily at 03:00 | Build the default branch of every repository that had a review in the last 7 days. See [Saved builds](previews.md#saved-builds). |
| `deployments:watchdog-stuck` | every 10 minutes | Recover deployments stuck while starting or destroying. |
| `yak:timeout-ci` | every 15 minutes | Advance or fail tasks stuck awaiting CI past `YAK_CI_TIMEOUT_MINUTES` (30). Look again at branches that wait for the default branch to pass, and end a wait after 24 hours. |
| `yak:healthcheck --exit-zero` | every 15 minutes | Run the health checks and alert Slack on failure. Exits 0 so a failing check is not also reported as a failed scheduled command. |
| `yak:scan-ci` | every 2 hours | Scan CI logs for flaky tests and create fix tasks. |
| `yak:cleanup` | hourly | Expire unanswered clarifications and remind about open ones. |
| `yak:cleanup-sandboxes` | hourly | Delete leftover sandbox containers from aborted runs. |
| `yak:reconcile-pr-state` | hourly | Record merged and closed state of Yak's PRs. |
| `repositories:sync-people` | every 10 minutes | Read from GitHub who can open each repository. |
| `yak:co-owner:sweep` | hourly | Expire and remind co-owner requests. |
| `yak:preview-repair:sweep` | hourly | Remind people about open preview repair PRs. |
| `yak:dataset-updates` | every minute | Queue the next step for each dataset that is due, has an update running, or has a data sandbox left to delete. |
| `yak:dataset-sweep` | hourly | Release dataset clones of vanished containers, delete unused old snapshots. |
| `yak:ssh-sweep` | hourly | Refresh cached GitHub keys, drop expired terminal keys. |
| `poll-pr-reactions`, `deployments:sweep-expired`, `deployments:gc-template-snapshots`, `deployments:backfill-open-prs` | hourly | Jobs: PR reactions, expired deployments, template snapshot cleanup, open PR backfill. |
| `yak:prune-session-store` | daily | Delete session files of threads closed longer than `YAK_THREADS_SESSION_RETENTION_DAYS` ago. |
| `yak:prune-thread-events` | daily | Delete the stored realtime events of threads closed longer than `YAK_THREADS_SESSION_RETENTION_DAYS` ago. |
| `yak:prune-step-images` | daily | Delete kept images of steps older than `YAK_THREADS_STEP_IMAGE_RETENTION_DAYS`, in open threads too. |
| `yak:prune-expired-cache` | hourly | Delete expired rows of the database cache. |
| `yak:claude-accounts-expiry` | daily | Mark expired Claude accounts and warn owners 14 days before a token expires. |
| `yak:video:prune`, `yak:observations:prune`, `yak:telemetry:prune` | daily | Delete old video artifacts, observations and telemetry events. |
| `model:prune` (device authorizations) | daily | Delete expired `yak login` device codes. |

## Artisan Commands for Operators

| Command | When to use it | Example |
|---|---|---|
| `yak:healthcheck` | Run every health check now and print the result. | `php artisan yak:healthcheck` |
| `yak:drain {--wait=300} {--max-wait=2700} {--poll=5}` | Before replacing containers by hand. The playbook runs it for you on the move to split containers and with `yak_drain_before_deploy`. See [Deploys and draining](#deploys-and-draining). | `php artisan yak:drain --max-wait=600` |
| `yak:resume` | Clear the drain flag so workers pick up jobs again. | `php artisan yak:resume` |
| `yak:resume-interrupted-tasks {--max-resumes=3}` | Requeue tasks a drain force-failed. A task is resumed at most `--max-resumes` times. | `php artisan yak:resume-interrupted-tasks` |
| `yak:dataset-fetch {repository} {--status}` | Turn on updates for a repository's dataset and queue an update now. The argument is the slug or the GitHub name, such as `acme/app`. It approves the logins and the size the repository's config asks for, and refuses a login for a public repository, or one whose visibility is not known yet (the hourly `yak:sync-repository-visibility` fills it). It prints the status, error and last output line of the newest update first. With `--status` it only prints them and changes nothing. | `php artisan yak:dataset-fetch acme/app` |
| `yak:setup-repo {slug}` | Re-run a repository's setup task. | `php artisan yak:setup-repo acme-storefront` |
| `yak:thread-sandboxes` | Run the sandbox lifecycle now, for example after raising a cap. | `php artisan yak:thread-sandboxes` |
| `yak:reap-account-slots`, `yak:ssh-sweep`, `yak:prune-session-store` | Run a scheduled sweep by hand. | `php artisan yak:reap-account-slots` |
| `yak:thread-drivers {--once}` | The supervised consumer loop. Run `--once` to do one read and exit while debugging. Do not start a second loop next to the supervised one. | `php artisan yak:thread-drivers --once` |
| `yak:credential-socket` | The supervised socket server. Not run by hand. | |
| `yak:video:rerender {--task=} {--failed-since=} {--dry-run}` | Re-dispatch video renders that never finished. | `php artisan yak:video:rerender --dry-run` |
| `yak:telemetry:export {table=runs} {--since=} {--until=} {--format=csv} {--output=}` | Export task runs or events. | `php artisan yak:telemetry:export runs --output=runs.csv` |

The one-time upgrade commands are on [Upgrading to threads](upgrading.md).

## Capacity and Lifecycle Settings

Set any of these in `yak_extra_env` in the vault (see [Setup](setup.md#other-settings)). The config key is under `config/yak.php`.

### Sandboxes

| Setting | Default | Env var | Config key |
|---|---|---|---|
| Sandboxes awake at once, per server | 8 | `YAK_THREADS_AWAKE_CAP` | `threads.awake_cap` |
| Sandboxes awake at once, per person | 4 | `YAK_THREADS_PERSON_AWAKE_CAP` | `threads.person_awake_cap` |
| Sandboxes awake at once, automation work | 3 | `YAK_THREADS_AWAKE_CAP_AUTOMATION` | `threads.awake_cap_automation` |
| Sandboxes of private conversations (Ask Yak), all people | 4 | `YAK_ASK_PLACES` | `ask.places` |
| Memory of each of them | 2GB | `YAK_ASK_SANDBOX_MEMORY` | `ask.sandbox_memory` |
| Conversations with a running Claude, all people | 6 | `YAK_ASK_SESSIONS` | `ask.sessions` |
| Memory of the container that runs all conversations | 2GB | `YAK_ASK_ROOM_MEMORY` | `ask.room_memory` |
| Free host memory below which idle sandboxes are stopped | 8 GB | `YAK_THREADS_MEMORY_FLOOR_GB` | `threads.memory_floor_gb` |
| Storage pool use above which stopped sandboxes are destroyed | 80% | `YAK_THREADS_POOL_WATERMARK_PERCENT` | `threads.pool_watermark_percent` |
| Minutes a paused sandbox must be idle before it can be evicted for capacity | 10 | `YAK_THREADS_EVICTION_GRACE_MINUTES` | `threads.eviction_grace_minutes` |
| Minutes a woken sandbox may sit without a turn before it is paused | 5 | `YAK_THREADS_WAKE_PAUSE_GRACE_MINUTES` | `threads.wake_pause_grace_minutes` |
| Minutes from paused to stopped | 30 | `YAK_THREADS_PAUSE_TO_STOP_MINUTES` | `threads.pause_to_stop_minutes` |
| Hours from stopped to destroyed | 72 | `YAK_THREADS_STOP_TO_DESTROY_HOURS` | `threads.stop_to_destroy_hours` |
| Longest a thread may ask to keep its stopped sandbox (hours) | 168 | `YAK_THREADS_MAX_DESTROY_AFTER_HOURS` | `threads.max_destroy_after_hours` |
| Seconds a sandbox gets to stop cleanly | 60 | `YAK_THREADS_STOP_TIMEOUT_SECONDS` | `threads.stop_timeout_seconds` |
| CPU cores per sandbox | 4 | `YAK_SANDBOX_CPU_LIMIT` | `sandbox.cpu_limit` |
| Memory per sandbox | 8GB | `YAK_SANDBOX_MEMORY_LIMIT` | `sandbox.memory_limit` |
| Disk per sandbox | 30GB | `YAK_SANDBOX_DISK_LIMIT` | `sandbox.disk_limit` |

With [sandbox servers](#sandbox-servers), a runner can have its own limit, and the limits per person and for automation work count over all servers. When a thread needs a sandbox and a cap is reached, Yak stops the oldest paused, idle sandbox. If none can be stopped, the thread waits and shows that it is waiting for a sandbox. A sandbox takes its place before it starts, so starts at the same time never go over a cap. A free place goes to the next in line when a sub-thread's sandbox is removed, and at each run of `yak:thread-sandboxes`.

### Turns, accounts and stacks

| Setting | Default | Env var | Config key |
|---|---|---|---|
| Concurrent turns per Claude account | 16 (set per account, 1 to 64) | Settings > Claude accounts | none |
| PR checks and setups at once on the main server | 4 | `YAK_ONE_SHOT_PLACES` | `sandbox.one_shot_places` |
| Seconds without an answer before a runner counts as lost for a check or a thread | 120 | `YAK_SANDBOX_SERVER_LOST_SECONDS` | `sandbox.server_lost_seconds` |
| Seconds without an answer before Yak rebuilds the sandbox of an automation's thread on another server | 600 | `YAK_SANDBOX_AUTOMATION_REBUILD_SECONDS` | `sandbox.automation_rebuild_seconds` |
| Deep checks at once per Claude account | 2 (set per account, 1 to 64) | Settings > Claude accounts | none |
| Runaway guard: assistant steps in one turn | 300 | `YAK_MAX_TURNS` | `max_turns` |
| Runaway guard: wall clock per turn, minutes | 240 | `YAK_THREADS_TURN_WALL_CLOCK_MINUTES` | `threads.turn_wall_clock_minutes` |
| Daily spend ceiling in USD for new work | 50 | `YAK_DAILY_BUDGET_USD` | `daily_budget_usd` |
| Minutes to wait for an account's usage limit to reset when Anthropic gives no time | 60 | `YAK_THREADS_USAGE_LIMIT_FALLBACK_MINUTES` | `threads.usage_limit_fallback_minutes` |
| Runner restarts after a crash before the turn fails | 3 | `YAK_THREADS_RUNNER_RESTART_CAP` | `threads.runner_restart_cap` |
| Sub-threads awake at once under one parent (0 means as many as fit) | 0 | `YAK_THREADS_CHILD_AWAKE_LIMIT` | `threads.child_awake_limit` |
| Times a failed sub-thread starts again by itself before its requester is asked | 2 | `YAK_THREADS_FAILURE_RETRIES` | `threads.failure_retries` |
| Stack alert: turns | 50 | `YAK_THREADS_STACK_ALERT_TURNS` | `threads.stack_alert_turns` |
| Stack alert: sub-threads | 12 | `YAK_THREADS_STACK_ALERT_CHILDREN` | `threads.stack_alert_children` |
| Minutes a parent waits for its children's results | 10 | `YAK_THREADS_CHILD_RESULT_WAIT_MINUTES` | `threads.child_result_wait_minutes` |

How the runaway guard stops a turn is described in [Threads](threads.md). Account behavior is in [Claude accounts](claude-accounts.md).

### Teleport, sessions and previews

| Setting | Default | Env var | Config key |
|---|---|---|---|
| Minutes without activity before a teleport expires | 30 | `YAK_TELEPORT_EXPIRY_MINUTES` | `teleport.expiry_minutes` |
| Days a closed thread's session files are kept | 30 | `YAK_THREADS_SESSION_RETENTION_DAYS` | `threads.session_retention_days` |
| Days an image that Claude read is kept for its step | 14 | `YAK_THREADS_STEP_IMAGE_RETENTION_DAYS` | `threads.step_image_retention_days` |
| Minutes of runner output kept in Redis for catch-up | 10 | `YAK_THREADS_STREAM_CATCHUP_MINUTES` | `threads.stream_catchup_minutes` |
| Branch deployments running at once | 6 | `YAK_DEPLOYMENTS_RUNNING_CAP` | `deployments.running_cap` |
| Minutes idle before a branch deployment hibernates | 15 | `YAK_DEPLOYMENTS_IDLE_MINUTES` | `deployments.idle_minutes` |
| Days before an unused branch deployment is destroyed | 7 | `YAK_DEPLOYMENTS_DESTROY_DAYS` | `deployments.destroy_days` |
| Running copies awake at once | 6 | `YAK_REVIEW_APP_RUNNING_CAP` | `review_app.running_cap` |
| Pull requests one person has awake at once | 2 | `YAK_REVIEW_APP_PER_PERSON_CAP` | `review_app.per_person_cap` |
| Minutes idle before a running copy sleeps | 15 | `YAK_REVIEW_APP_IDLE_MINUTES` | `review_app.idle_minutes` |
| Minutes idle before a running copy can lose its place to another person | 3 | `YAK_REVIEW_APP_GRACE_MINUTES` | `review_app.grace_minutes` |
| Hours before an unused running copy is removed | 24 | `YAK_REVIEW_APP_REMOVE_HOURS` | `review_app.remove_hours` |
| Memory of one running copy in MB | 4096 | `YAK_REVIEW_APP_MEMORY_MB` | `review_app.memory_mb` |
| Web workers of one running copy | 2 | `YAK_REVIEW_APP_WEB_WORKERS` | `review_app.web_workers` |
| Seconds one step of a case may take | 180 | `YAK_REVIEW_APP_CASE_TIMEOUT_SECONDS` | `review_app.case_timeout_seconds` |

## Datasets

This section is for the operator of the server. [Datasets](datasets.md) explains the feature: how to set one up, approve it, manage logins and read its status.

Yak downloads a dataset into a data sandbox and keeps it in one Incus volume for the repository. Each thread and preview sandbox of that repository gets a copy-on-write clone, attached as device `data` at `mount_path`. A repository without data costs no Incus call.

### What starts an update

A thread or a preview never starts a download. An update starts when all of these hold:

- An admin turned the dataset on. Two ways exist, and both queue an update. The first is **Approve and download** on the **Dataset** section of the repository's settings, which shows the login names and the size. It refuses with "The settings changed. Check them again." when the repository's config no longer asks for exactly those. The second is `php artisan yak:dataset-fetch acme/app` on the server, which approves what the config asks for now. A change to the logins or a larger size needs a new yes. Only an admin of Yak who can open the repository can approve, turn off or start an update.
- The dataset is due. `data.check_every_hours` (default 24) sets how often Yak checks. A failed update is tried again after 10 minutes, then after 1 hour, then at the normal interval.
- The storage pool is below its watermark (`YAK_THREADS_POOL_WATERMARK_PERCENT`, 80). Above it, an update does not start and a running one stops. Yak waits 30 minutes and tries again.
- The repository is not public when the data needs a login (see [Public repositories](datasets.md#public-repositories)).

`yak:dataset-updates` runs every minute and queues one step at a time. On the **Dataset** section, **Turn off** stops updates and keeps the data, and **Update now** (**Retry now** after a failure) starts an update at once. Two clicks start one update. `yak:dataset-fetch acme/app` also starts one now. An update that ends with the same files as the current version adds no version.

### Logins in the server's environment

Admins save the logins of datasets in the dashboard (see [Logins](datasets.md#logins)). Yak encrypts them in the database with `APP_KEY`. It also reads logins from the environment as `YAK_DATASET_SECRET_<NAME>`: `DATA_PASSWORD` in the config is the variable `YAK_DATASET_SECRET_DATA_PASSWORD`. In the Ansible install, they come from the `yak_dataset_secrets` dictionary. Yak uses a variable only while no login with that name is saved, so existing installs keep working. To move one, choose **Move into Yak** on the **Dataset logins** page, then remove it from `yak_dataset_secrets` and deploy. Yak copies the value itself. If you remove a saved login while its variable is still there, Yak uses the variable again.

After a change of `APP_KEY` without the old key in `APP_PREVIOUS_KEYS`, Yak cannot read the saved logins, and updates wait as if they had no value. Save them again.

### S3 form

The S3 form (`prefix` and `version_key`) reads from an S3-compatible store that you configure once for the whole host:

| Env var | Default | Meaning |
|---|---|---|
| `YAK_DATASETS_S3_ENDPOINT` | none | Endpoint URL. Required. |
| `YAK_DATASETS_S3_BUCKET` | none | Bucket. Required. |
| `YAK_DATASETS_S3_ACCESS_KEY`, `YAK_DATASETS_S3_SECRET` | none | Credentials. Required. Use a key that can only read this bucket. |
| `YAK_DATASETS_S3_REGION` | `us-east-1` | Region. |
| `YAK_DATASETS_S3_PATH_STYLE` | `true` | Path-style addressing. |

The S3 credential goes only to the short-lived data sandbox. The sandbox for this form is a copy of the base template with no checkout of the repository. The base template must have the `aws` CLI; `yak-base` does not ship it.

### Limits and keep rules

| Setting | Default | Env var |
|---|---|---|
| Longest an update may run, in minutes | 720 | `YAK_DATASETS_FETCH_TIMEOUT_MINUTES` |

- Yak keeps the current version and any older version that a live clone still uses. The hourly `yak:dataset-sweep` deletes the other snapshots.
- Yak keeps the newest 30 update records of each dataset.
- The size limit of the volume is the size an admin approved. With no size, the volume has no limit.
- Removing the `data` block from the config stops new downloads. Sandboxes keep the last data until the repository is deleted.
- A warning in the log, "A main data volume exists and no dataset names it", means the pool holds a `yak-data-*` volume, older than an hour, that no dataset row names, for example after a database restore or a second install on the same pool. The sweep never deletes such a volume and logs the warning at most once a day for each. It cannot tell a volume whose repository removal is still queued from a stray one, so the warning can appear for a volume that is about to go. Check that no repository uses it, then remove it by hand: `incus storage volume delete <pool> <name>`.
- Deleting a repository deletes its dataset records and queues the removal of its data sandbox, snapshots and volume. A volume that a running sandbox still has attached stays until that sandbox stops. The job tries again every 10 minutes, and the sweep removes the clones.
- `version_file` is read from the config but has no effect yet. A dataset has one version.

### What a sandbox does with new data

A sandbox does not change data while it runs. A thread start or a preview start swaps in a newer version at its next start. The swap has a 300 second deadline. When it runs out of time, the sandbox starts with the data it had, and the next start tries again. A preview that stays `Starting` is moved on by the watchdog after 30 minutes by default (`YAK_DEPLOYMENTS_STUCK_STARTING_MINUTES`, never less than the 25 minute lock). A missing or failed dataset never blocks a sandbox from starting. Threads and previews share the 300 second deadline. A thread start that only saves work, to keep its branch, gives no newer data.

### Failures

[When a download fails](datasets.md#when-a-download-fails) lists the reasons and what to do. On the server, `docker exec yak php artisan yak:dataset-fetch acme/app --status` shows the status, the error and the last line of output, with logins removed.

## Session Store

Claude's session files for each thread are stored encrypted, so a thread can resume after its sandbox is destroyed. After that, the store is the only copy of the conversation.

| Part | Where |
|---|---|
| File index and entries | Database tables `session_files`, `session_file_segments`, `session_entries` |
| Encrypted segments | `YAK_THREADS_SESSION_STORE_PATH`, `/data/session-store` in the container, `/home/yak/data/session-store` on the host |
| Key | `YAK_SESSION_STORE_KEY`, from the vault variable `yak_session_store_key` |

The cipher is libsodium secretbox with a 32-byte key. Yak never stores the key in the database.

- Never change the key once threads exist. Sessions encrypted with the old key become unreadable.
- Keep the key in the vault, apart from your backups of `/home/yak/data`. A leaked backup then cannot be decrypted.
- Back up the database and the store directory together. The index and the segments must match.

Closed threads lose their session files after `YAK_THREADS_SESSION_RETENTION_DAYS` (30 days) through `yak:prune-session-store`.

## Deploys and Draining

A deploy replaces the web container and starts a new worker container, and the `yak-container` role keeps that from cutting off running work. The role works in this order:

1. Pulls the new image.
2. Waits up to 40 minutes (`yak_worker_address_wait_retries`, 240 tries, one every 10 seconds) for a free worker address. There are two (`yak_worker_addresses`), and a stopped worker container keeps its address until its last job ends. A worker container of this same release that was already told to stop, or has exited, counts as an old one too, and the deploy starts a new container. If an earlier deploy was cut off and left two releases' workers running, the newer one is told to stop first. The current workers keep taking jobs meanwhile. If no address comes free, the deploy fails and the current workers keep working.
3. Drains, but only when the existing `yak` container still runs every process (the one-time move from the all-in-one container) or the run passes `-e yak_drain_before_deploy=true`. A full run passes that flag when you want a drain. `yak:drain --wait=300 --max-wait=2100` sets a flag so workers stop picking up new one-shot jobs (PR checks and repository setup), then waits for one-shot tasks in Running or Retrying to finish. A task that has been silent for 15 minutes and for at least `--wait` seconds is force-failed. At `--max-wait` (`yak_drain_max_wait_seconds`, 2100) every one-shot task still in flight is force-failed. Thread work keeps starting meanwhile: a thread's turn runs on its sandbox runner, outside the Yak container. Last, the drain holds every job for up to 300 seconds while workers finish the jobs they hold. Drain is best-effort: if it fails, the deploy goes ahead. A normal deploy skips it, because the previous release's worker container finishes its jobs on its own.
4. Runs `php artisan migrate --force` in a one-off container (`yak-migrate`) from the new image. The deploy fails if the migration fails, before any new container starts.
5. Starts this release's worker container, `yak-workers-<first 12 characters of the image tag>`, with the command `worker`, and waits up to five minutes until its queue workers run. If they do not, the deploy fails: the new container is told to stop and the workers of the earlier release keep working. The new workers take no job yet, because a job they queue could have a class that the earlier release does not know.
6. Retires the worker containers of earlier releases: sets their restart policy to `no` and sends SIGTERM. Each worker takes no new job, finishes the one it runs (up to 3600 seconds) and its container exits. The deploy does not wait for them. Then the new workers start to take jobs. If a deploy dies before this step, they start on their own 15 minutes after their container started.
7. Replaces the web container `yak` (command `web`, 60 second stop timeout). The file `/run/yak-updating` is there from just before the replacement until Yak answers `/up`, for at most about three minutes, or about eight when requests hang instead of failing. While it is there and Yak does not answer, Caddy answers 503 with the header `X-Yak-Updating`: open pages show the "Yak is updating" card, and a page load gets `/etc/caddy/yak/updating.html`, which opens Yak by itself when it is back. Without the file, a Yak that does not answer is a plain 502. The Caddy part comes from the `ssl` role, so run the playbook once with `--tags ssl` after an upgrade that changes it.
8. Runs `yak:resume` to clear the drain flag, `yak:queue:move-database-jobs` to move leftover rows from the old database queue to Redis, and `yak:resume-interrupted-tasks` to requeue the tasks the drain failed. Then it removes exited worker containers and old images.

On the move from the all-in-one container, the web container replaces it first (step 7 before step 5), so the new worker container starts only after the old workers are gone. `yak:queue:requeue-orphans` hands every job a killed worker still held back to its queue. The all-in-one container runs it on start. For a worker container the deploy runs it, just before the new workers start to take jobs: after that move, or when no other worker container was found. Otherwise it would take jobs a retiring worker still holds and run them twice.

See the retiring workers with `docker ps --filter name=yak-workers-`. A worker container that is still listed is finishing a job.

Two releases run at the same time for up to an hour, so each deploy must work with the release before it:

- A migration must work with the previous release's code. Add a column in one release, drop or rename it a release later.
- Queued job classes and their constructor arguments must stay readable by both releases for one deploy.

To deploy sooner on a run that drains, set a smaller `yak_drain_max_wait_seconds` or `yak_drain_wait_seconds` in the vault. The drain refreshes its flag on every poll and the flag expires 10 minutes later, so a deploy that dies mid-drain stops holding jobs on its own.

To replace containers by hand, run `yak:drain` first and `yak:resume` and `yak:resume-interrupted-tasks` afterwards. If workers stay paused after a failed deploy, `yak:resume` clears the flag.

Threads themselves live in their sandboxes and in the broker, not in the container. A thread that is between turns is untouched by a deploy. Restarting `yak-broker` is also safe: it finds each channel again in Redis and the runners resume from their session.

## Backups

Yak does not schedule backups. Set up your own, and test a restore.

| Back up | Why | Where |
|---|---|---|
| MariaDB dump | Threads, tasks, accounts, the session store index. `docker exec yak-mariadb mariadb-dump --single-transaction --routines --triggers -uroot -p yak` | Container `yak-mariadb` |
| `/home/yak/data` | Task artifacts, legacy Claude transcripts and the session store segments | Host |
| `/etc/yak` | `app_key` and the environment files. Holds secrets: encrypt the copy. | Host |
| The vault and its password | Source of every other secret, including `yak_session_store_key`. Keep it apart from the data backups. | Your machine |

You do not need to back up Redis (queues and streams are transient), sandboxes, repository templates, previews or datasets. Yak rebuilds templates and previews and refetches datasets. `/home/yak/.claude` holds only the optional shared login.
