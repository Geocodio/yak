# SSH and terminal

You can open a shell in a thread's sandbox two ways: the Terminal panel on the thread page, and `yak ssh` from a paired computer. Both reach the same sandbox. Use them to run commands, inspect files, or let `scp` and your editor's remote mode work on the thread's checkout.

## Who can connect

A shell opens only when all of these hold:

- You can see the thread and can drive it (the same rights you need to message Claude).
- The thread is open, not closed.
- The thread is on Yak. While it is on your computer there is no sandbox to open ([teleport.md](teleport.md)).
- The sandbox exists. A destroyed sandbox must be restored from the thread page first.
- You have at least one SSH key on Yak (for `yak ssh` and `scp`). The Terminal panel does not need your own key.

On a private thread only its owner can connect. See [threads.md](threads.md).

## SSH keys

Settings, "SSH keys" controls which keys can connect as you.

![The SSH keys settings page with GitHub keys, extra keys and the config snippet](screenshot-ssh-keys.png)

- "From your GitHub account" (read only). If your Yak user has a linked GitHub account, Yak trusts the public keys at `github.com/<login>.keys`. It caches them for 5 minutes and refreshes them each time you connect. "Refresh now" refreshes right away. Add or remove these keys on GitHub. If GitHub cannot be reached for more than 7 days, the page warns that the list is old; connections keep working with the last known keys.
- "Extra keys": for a key that is not on GitHub, such as a work computer or a hardware token. Select "Add a key", paste one public key line (it starts with `ssh-ed25519` or `ssh-rsa`, like the contents of `id_ed25519.pub`) and select "Add key".
- Remove an extra key with its remove button and "Remove key". That key can no longer open a shell. Sessions already open keep running until they end.
- With no keys the page says "No SSH keys yet, so nobody can open a shell with your account. Link GitHub or add a key below."

The same page has a "Set up your computer" block with the config snippet described below.

## yak ssh

Install and sign in first ([teleport.md](teleport.md#install)). Then use the thread id from the thread page URL:

```
yak ssh k7m2x9qd
```

The command asks Yak for the connection details and runs `ssh` through the jump host as your own user in the sandbox (named after you, see [Who you are in the shell](#who-you-are-in-the-shell)). Host keys are accepted the first time you connect (`StrictHostKeyChecking=accept-new`) and stored under a per-thread alias, so one thread's key never clashes with another's. Connecting waits up to 60 seconds. Flags and errors are in [cli.md](cli.md#yak-ssh).

### Config for scp and editors

```
yak ssh --config 42
```

prints an entry to paste into `~/.ssh/config`:

```
# Yak thread 42
Host fix-checkout-bug-a1b2c3
  HostName 127.18.4.17
  User jane-cooper
  ProxyJump yak-jump@yak.example.com:2222
  HostKeyAlias fix-checkout-bug-a1b2c3
  StrictHostKeyChecking accept-new
  ServerAliveInterval 15
```

The alias is the thread's name; the address and jump host come from your Yak. With the entry in place, plain tools work:

```
ssh fix-checkout-bug-a1b2c3
scp fix-checkout-bug-a1b2c3:/workspace/report.txt .
```

For VS Code Remote - SSH or another editor's remote mode, pick the same host alias. Run `yak ssh --config <thread>` again for each thread, because each has its own alias. `yak ssh --config -A <thread>` adds `ForwardAgent yes` (see [Pushing to GitHub](#pushing-to-github)).

### Host key fingerprints

Yak prints `Host key fingerprints Yak expects for <alias>: ...` when it knows them. If it prints nothing, the first connection trusts the key it sees and later ones check it against that key.

### Who you are in the shell

Every shell, from the Terminal panel and from `yak ssh`, runs as a user of your own, named after you: the part of your email before the @, such as `jane-cooper` for `jane.cooper@acme.com`. When that leaves nothing usable, Yak uses your GitHub login. Yak picks the name once and keeps it, so a later change of email or GitHub login does not change it. If another person already has the name, or it is one a sandbox uses for something else (such as `root` or `docker`), Yak adds a number (`jane-cooper-2`). If a sandbox turns out to have a user of its own by your name, Yak moves you to the next number the next time it writes the keys, and `yak ssh` picks up the new name. Yak makes the user the first time you connect to a sandbox. It has no `sudo` and no Docker access, and it cannot read the folder where Yak keeps its GitHub sign-ins. Your home folder is yours alone, so a teammate with a shell in the same sandbox cannot read your files or your token. Every person's user can read and write the code under `/workspace`, and the files you create stay writable by teammates and by Claude, which runs as the user `yak` and keeps `sudo`. Docker is agent-only, because access to Docker is root access.

An SSH config you saved earlier that still says `User yak` or `User dev` is refused with a message. Run `yak ssh --config <thread>` again. `yak ssh` itself always uses the right user.

### Pushing to GitHub

When you open a shell from the Terminal panel or with `yak ssh`, Yak gives your user your git name and email, and, if you linked GitHub in Yak, your GitHub token. `git pull`, `git push` and `gh` then act as you, with your permissions, on the repositories the Yak GitHub App can reach. Commits carry your name and your GitHub noreply address. The token arrives a few seconds after the shell opens.

The token stays while you have a shell open in that sandbox. Within a few minutes of your last shell closing, Yak removes it and ends it at GitHub. Claude can read anything in the sandbox, so close your shells when you are done. Threads that work on a public repository never get your token, because outside text drives their agent. A shell from a plain `ssh` with a saved config gets the token another of your shells already placed, if any; open the first one with `yak ssh`.

To push with your own SSH key instead, forward your agent: `yak ssh -A <thread>`, or `yak ssh --config -A <thread>` for a saved config. In a shell with a forwarded agent, git reaches `github.com` over SSH, and the key never leaves your computer. While the shell is open, anything in the sandbox could use the agent, as with any forwarded agent. The Terminal panel cannot forward an agent.

### Shells and build Macs

A thread uses a build Mac only while everyone who could have changed its files has write access to the repository. So Yak keeps a record for each thread: the person of every Terminal shell, and, when the sandbox takes an SSH connection, every person whose key is in the sandbox at that moment, because Yak cannot tell which key will be used. A person with read access on that record turns Mac builds off for the thread. No thread can use a build Mac yet: the record counts from the release after which every running copy of Yak writes it.

## Waking a paused sandbox

Yak pauses idle sandboxes. Connecting wakes the sandbox, and the shell counts toward the awake limit of sandboxes running at once (see [threads.md](threads.md)). If every slot is in use, `ssh` prints `yak: waiting for a free sandbox` and keeps waiting for up to 90 seconds before it gives up. An open shell keeps the sandbox awake until you close it.

## Session limits

| Limit | Value |
| --- | --- |
| Shells open on one thread from the Terminal panel | 4 |
| Terminal shells across all of Yak | 64 |
| Longest a shell can stay open | 12 hours |
| Idle terminal shell | Closed after 30 minutes with no traffic |
| Reachable sandboxes per key | 200 |

The same limits hold for a terminal in [your running copy of a pull request](previews.md#a-terminal-in-your-copy), counted for each copy.

A terminal shell uses a short-lived key. The page asks for a one-time token that works for 60 seconds, and the key lasts 15 minutes unless a shell is open.

## The Terminal panel

Open the Terminal panel on the thread page. Each tab is its own shell: the first is "main", more are "shell 2" and so on, and a thread with a preview gets a "dev server" tab. "Closing a tab ends its shell." The footer shows "The same shell as `yak ssh <thread>`" with a copy button, plus links to SSH keys and these docs.

![The Terminal panel connected to a thread sandbox, with two tabs and the footer](screenshot-terminal-panel.png)

| State (pill) | What you see |
| --- | --- |
| "Connecting" | "Connecting to the sandbox..." If the sandbox was paused: "Waking the sandbox..." and "The sandbox was paused. Opening a terminal wakes it and counts toward the awake limit." |
| "Waiting" | "Waiting for a free sandbox". Other sandboxes use every slot. It opens when one is free, and gives up after about 2 minutes with "No sandbox slot became free. Try again in a moment." |
| "Connected" | A live shell. |
| "Disconnected" | "The terminal lost its connection". Select "Reconnect" to open a new shell. Anything typed while disconnected was not sent. Yak retries up to 5 times by itself. |
| "Refused" | "The terminal session was refused" with a reason. |
| "Unavailable" | "The terminal is unavailable" with a reason. |
| "Not connected" | The panel has not started a shell yet. |

Messages that replace the shell:

| Message | Meaning |
| --- | --- |
| "This thread is closed, so its sandbox has no shell." | Closed thread. |
| "The sandbox was destroyed." with "Restore it from the thread page to get a shell again." | Restore the sandbox. |
| "This thread runs on your computer" | Teleport the thread to Yak and the terminal appears. |

Reasons shown after "Refused" or "Unavailable": "This thread is closed.", "This thread is running on a computer.", "This thread has no sandbox yet.", "Too many shells are open on this thread.", "The shell ended.", "The connection dropped.", "Could not reach Yak.".

## Errors

| Message | Where | Fix |
| --- | --- | --- |
| `Yak has no SSH key for you yet. Add one at <url>` | `yak ssh` | Add a key in Settings, SSH keys. |
| `This thread is closed, its branch and PR carry the result.` | `yak ssh` | Nothing to open. |
| `Teleport it up first, preview, terminal and ssh are unavailable for a thread on your computer.` | `yak ssh` | Run `/yak:yak teleport` from the session. |
| `The sandbox was destroyed. Restore it from the thread page: <url>` | `yak ssh` | Restore it, then retry. |
| `SSH access is not set up on this Yak.` | `yak ssh` | Ask your operator. |
| `Permission denied (publickey)` | `ssh`, `scp` | The key you offered is not one Yak knows. Use a key listed in Settings, SSH keys, or load it in your agent. |
| `yak: waiting for a free sandbox` | `ssh` | Wait, or close an idle thread's shell. |
| `Too many shells are open on this thread.` | Terminal | Close a tab. The limit is 4 per thread. |

## For operators

The jump host, wake proxy and terminal bridge are set up by the `yak-ssh` Ansible role. The settings are `YAK_SSH_JUMP_HOST`, `YAK_SSH_JUMP_PORT` (default 2222), `YAK_SSH_JUMP_USER` (default `yak-jump`) and `YAK_SSH_DOCS_URL`. See [operations.md](operations.md) for the jump host.
