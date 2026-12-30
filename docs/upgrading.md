# Upgrading to Threads

This page is for an operator who runs the previous version of Yak, where each task was one Claude CLI run in a fresh sandbox, and wants to move to the version built on threads. A fresh install does not need it: see [Setup](setup.md).

## What Changes for Users

- Work happens in [threads](threads.md): one sandbox, one Claude session and one Claude account that stay with a conversation across turns. Channels still create tasks, and each task runs as a turn in a thread. See [Concepts](concepts.md).
- Everyone runs on a [Claude account](claude-accounts.md) (a setup token or an API key) instead of the shared login on the server.
- People can [teleport](teleport.md) a thread to their own computer, use the [`yak` CLI](cli.md), and connect over [SSH](ssh.md) or the browser terminal.
- Threads have [previews](previews.md), can split into [sub-threads](sub-threads.md), can span [several repositories](multi-repo.md) and can notify people by [push](notifications.md).
- Repository settings that lived in the database move into `.yak/` files in each repository. See [Repository config](repo-config.md).

## What Changes on the Host

| Area | Change |
|---|---|
| Queue | Workers read Redis only (`QUEUE_CONNECTION=redis`). A new `yak-redis` container holds the queues. |
| New host services | `yak-broker` (with the auth proxy), `yak-jump-sshd`, `yak-wake`, `yak-termbridge`. |
| New container programs | `yak-thread-drivers`, `yak-credential-socket`, `reverb`. |
| New queues | `yak-render`, `yak-deployments`, `yak-poll` join `yak-claude` and `default`. `yak-claude` jobs now time out after 3600s. |
| Sandboxes | One sandbox per thread, named `yak-thread-<id>`, stopped and destroyed by timers. The sandbox network gets an ACL and the sandbox base image is rebuilt (`yak_sandbox_base_version` 5). |
| Claude login | The shared `claude login` session is no longer used by threads. |
| Firewall | Port 2222 opens for the SSH jump host. |
| Build tools | The machine that runs Ansible needs Go 1.26+ and Node.js. |
| Telemetry | A `yak-telemetryd` container holds System page metrics. |

[Operations](operations.md) describes each part.

## New Required Vault Variables

The playbook stops before it changes anything if these are missing. Generate each as shown in [Setup](setup.md#required-variables).

| Variable | Generate with |
|---|---|
| `redis_password` | `openssl rand -hex 32` |
| `telemetryd_ingest_token`, `telemetryd_query_token` | `openssl rand -hex 32` each |
| `yak_session_store_key` | `openssl rand -base64 32` (never change it afterwards) |
| `reverb_app_id`, `reverb_app_key`, `reverb_app_secret` | random strings |
| `yak_ssh_internal_token` | `openssl rand -hex 32` |

Keep `yak_app_key` as it is. The old database holds values encrypted with it. The playbook reads `/etc/yak/app_key` from the server if the vault value is blank.

## Upgrade Steps

Do these in order. Pick a quiet time: the container is recreated.

1. Back up the MariaDB database and `/home/yak/data`. The migrations add tables and columns and drop the `risk_profiles` table, so a dump is the only way back for that table. See [Backups](operations.md#backups).
2. Install Go 1.26+ and Node.js on the machine that runs Ansible.
3. `git pull` the release, add the new variables to the vault.
4. Run the full playbook: `ansible-playbook ansible/playbook.yml`. Do not use `--tags yak-container` for this first run, because the broker, SSH and sandbox network roles are not in that tag. In order, the playbook:
   - rebuilds the sandbox base image, adds the sandbox ACL and the firewall rules;
   - starts Redis, the broker and telemetryd;
   - drains running work (`yak:drain`), recreates the container (the entrypoint runs `php artisan migrate --force`), and runs `yak:resume`;
   - runs `yak:queue:move-database-jobs` to move jobs left in the old `jobs` table onto Redis, then `yak:resume-interrupted-tasks` to requeue tasks the drain failed;
   - installs the SSH services.
5. Mark old previews as gone. Branch deployments whose containers no longer exist must not show as running. The playbook does not run this, so you do:

   ```bash
   docker exec -u www-data yak php artisan yak:mark-deployments-gone --dry-run
   docker exec -u www-data yak php artisan yak:mark-deployments-gone
   ```

   It needs the `incus` command on the host. Marked previews rebuild on demand.
6. Sign in and add the first Claude account. The migration makes the person with the lowest user id an admin, unless `YAK_SYSTEM_ACCOUNT_ADMIN_IDS` is set. Admins add more admins under Settings > People. Without a usable account a new task cannot start a thread, so tasks resumed in step 4 fail until you do this. After adding the account, retry them from the dashboard. Steps: [Setup, First sign-in](setup.md#first-sign-in).
7. Ask each person to add their own account under Settings > Claude accounts, or let them use the shared Yak account.
8. Move repository settings into the repositories. This opens one pull request per active repository and does not change anything else. Merge them, then check each repository:

   ```bash
   docker exec -u www-data yak php artisan yak:migrate-config --dry-run
   docker exec -u www-data yak php artisan yak:migrate-config
   ```

   Use `--repo=<slug>` for one repository. A repository that already has `.yak/` files is skipped. The pull request no longer writes a risk profile; concerns come from a file you draft in step 9.
9. Convert any `.yak/risk-profile.yml` to the concerns format (`version: 2`). Yak no longer reads the older format (`version: 1`) or the `risk_profiles` database table, which the migrations drop. A repository whose file is still `version: 1` counts as invalid: with the co-owner gate on `enforce`, every change is held, and risk-based approvals approve nothing. Open the repository's **Approvals** page and use **Draft concerns** to get a pull request with a version 2 file, then merge it. Details: [Repository config](repo-config.md).
10. Repository templates built on an older base image are out of date. Re-run setup for a repository (`yak:setup-repo <slug>` or **Run setup again** in its Sandbox section) if its first thread reports a stale or missing template.
11. If you used the shared login before, you can stop running `yak-claude-login`. The System rows "Claude CLI" and "Claude Max Session" still probe it and may stay red. Threads do not depend on them.

### Tasks in flight

`yak:drain` waits for Yak checks and repository setups in Running or Retrying (up to `yak_drain_max_wait_seconds`, 2100 by default) and force-fails what is left. Thread turns run on their sandbox runners and carry on through the recreate. `yak:resume-interrupted-tasks` requeues those tasks, at most three times each. Tasks awaiting CI or a clarification are left alone and continue under the new version. Jobs left in the database queue move to Redis in step 4, so none are lost or run twice.

## Rollback

The old agent path is gone, so a rollback is a redeploy of the previous image, not a switch.

1. The new migrations add tables and columns and drop the `risk_profiles` table. The previous version expects that table, so roll back that one migration first (`php artisan migrate:rollback --path=database/migrations/2026_12_04_125837_drop_risk_profiles_table.php` in the new image) or restore the dump from step 1.
2. Check out the previous release and redeploy its image with its own playbook: `ansible-playbook ansible/playbook.yml --tags yak-container -e yak_image_tag=<previous sha>`. Use the vault and roles of that release, since the old image expects the database queue.
3. Jobs queued on Redis while the new version ran stay in Redis and do not run on the old version. Let the queues empty before you roll back.
4. Threads and their session data stay in the database, unused by the old version.

If the database itself is damaged, restore the dump from step 1.

## Later changes

### Repositories follow GitHub

Yak now shows a person only the repositories that they can open on GitHub, and asks for a co-owner on every repository. Before you upgrade:

1. Make sure that the GitHub sign-in works. `YAK_GITHUB_APP_CLIENT_ID` and `YAK_GITHUB_APP_CLIENT_SECRET` must be set (`github_app_client_id` and `github_app_client_secret` in the vault), and the playbook stops without them. See [Channels](channels.md#user-sign-in-with-github).
2. Ask everyone to connect GitHub in **Settings > Profile**. Whoever has not done so sees no repositories and no threads in them until they do, and Yak refuses their requests from Slack, Linear and email with a link to connect.
3. Look at who has write access on GitHub. People with write access open pull requests through Yak without a second person. Give read access to those whose risky changes somebody should look at first.
4. Decide where the co-owner gate must stay off, and add `co_owner_gate: {mode: off}` to `.yak/config.yml` there. A repository without `.yak/risk-profile.yml` holds every change of a person with read access.

After the upgrade Yak reads who can open each repository, which takes a few minutes. The playbook starts this by itself. Outside Ansible, run `php artisan yak:resume` in the container after the upgrade, or wait up to ten minutes. Pages say "Looking up your repositories" until then.

### Yak sets up Sentry alerts itself

Installs that use the Sentry channel do this once. Nothing else needs to change, and no alert rule has to be made by hand any more.

1. Give the Sentry internal integration the **Alerts: Read & Write** permission, next to Issue & Event, Project and Organization read.
2. Add `sentry_app_slug` (the integration's slug, not a secret) and `sentry_sandbox_auth_token` (a second integration's token with only the three read permissions) to the vault. See [Channels > Sentry](channels.md#sentry-optional).
3. Run the full playbook once. A quick app deploy does not rewrite the environment file or `mcp-config.json`. Until you set `sentry_sandbox_auth_token`, sandboxes get no Sentry MCP server.
4. Yak then creates an alert for every linked project, and deletes any hand-made alert that points at its integration (each one appears on the Observations page).

### The check is now "Yak check"

The check that Yak posts on a commit is now **Yak check**. Before, it was **Yak review**. A repository whose branch protection or ruleset requires `Yak review` must be changed by one of its admins: in GitHub **Settings**, **Branches** (or **Rules**), remove `Yak review` from the required status checks and add `Yak check`. Until then, merges there wait.

## Checklist

- `https://yak.example.com/health` shows Queue Worker, Redis, Incus Daemon and Sandbox Base Template green.
- `systemctl is-active yak-broker yak-wake yak-termbridge yak-jump-sshd` prints `active` four times.
- `docker exec yak pgrep -fa 'yak:thread-drivers|yak:credential-socket|reverb:start'` lists all three.
- `jobs` is empty: `docker exec yak-mariadb mariadb -uroot -p -e 'select count(*) from yak.jobs'` prints 0.
- `yak:mark-deployments-gone --dry-run` reports a total of 0.
- A new thread on a test repository streams output and ends in a PR.
- A message sent to an existing thread from the dashboard starts a new turn.
- `yak ssh` to a thread connects through port 2222.
- Each repository has a merged `.yak/` pull request.
