# Public repos

Anyone can write issues, comments and code on a public GitHub repo, and Yak reads them. A thread that works in a public repo therefore runs with limited access, so a trick written by an outsider finds less that is private. This page says what is limited, what you see, and what the limits do not cover.

## Who can start Yak

The limits are about what Yak reads after it starts. Who may start it is a separate rule. A person on GitHub starts or steers Yak only when their GitHub account is linked to a Yak user who can open that repository on GitHub, or they have write access to the repository. Bots never count as people. Yak does not check a pull request from a bot in a repo that counts as public, and does not check or preview pull requests from forks. See [Channels](channels.md).

## When a repo counts as public

A repo is public when GitHub says so. If Yak does not know yet, it counts as public. An internal repo counts as private.

The thread keeps the limits it started with. They do not switch off during its life. Only connections have a switch, and only in a thread that was started from outside. A sub-thread of a limited thread is limited too.

## What is off

A thread in a public repo:

- reaches only that repo with its git and `gh` tokens
- has no shared MCP config, no forwarded environment variables and no private registry login. Connections stay on for a turn only when a person started the thread or turned connections on in it, only people with write access to the repo take part, and the turn comes from a person's message. The thread of a Sentry alert can also use the Sentry tools that only read without a click, from its first turn. Otherwise the thread shows that connections are off, with the reason (see [Connections](connections.md)). That turn makes no new connection calls, but the thread keeps one Claude session, so what an earlier person turn read through a connection is still in it
- cannot add a repo, start a sub-thread in another repo or propose automations. It can start a separate thread in another repo, or send a message to a thread there, when you ask for it
- gets a pull request that Yak builds without the thread link, the channel or ticket, the dashboard links, links to private pull requests, or any person's name except a GitHub login. The branch is named from a public id, not from a ticket. The text the agent writes is only guided by instructions to keep private facts out, so a person reads it
- gets commits with the name and GitHub noreply address of the person Yak works for, as when they commit on their own computer
- keeps what people from outside write away from Claude until a person who may start Yak presses **Let Yak fix it** on it
- answers review comments with a fixed text ("Fixed in 1a2b3c4.", "Not fixing this."). Yak fixes feedback by itself there too, but what the agent writes about a fix stays in the thread

Yak checks, setup and previews of a public repo get the same limited sandbox, with a git token that only reads. Setup runs `.yak/setup.sh` without build credentials, and a template that was built before the repo counted as public is destroyed and set up again before any thread or preview uses it. A preview that waits for that ends with a message; start it again when setup is done. A preview that was already running when a repo was public before this version is not ended; a person removes it.

A reviewer's running copy of a pull request, its cases and its video have the same limits, and get no dataset and no Linear issue.

Yak can still find and read other threads, as in a private repo: only threads that the person who asked can open, and that everybody who sees the current thread can open too. A turn that no person asked for reads only team threads of the same repo that ran under these limits and never used a connection or looked up another thread, because those can hold private text. A sub-thread works for the person who wrote its brief, also in a turn that Yak starts by itself, such as a new try after a failed check, so it can read what that person may open. When nobody wrote the brief, it follows the rule for a turn without a person. A follow-up thread is told which thread it follows, so it can read what was done there.

A person can share a key with a thread in a public repo, after a stronger warning when Claude can see the key. See [Keys and logins](keys.md).

A thread in a [project](projects.md) gets the files, instructions and decisions of that project, also when it works in a public repo. Its instructions say that they are private and must not go into commits, branches or pull requests. That is an instruction and not a lock, so read the pull request with that in mind.

Yak can also read the repo, push branches, change files in `.github/workflows` when the GitHub App has the Workflows permission, open pull requests and reach the internet for docs and public packages.

## What you see

- A blue "Public repo" badge wherever the repo is named. When you add a public repo next to a private one, the New thread form also says that the public part runs in its own sub-thread.
- On the Overview panel and in the repo settings, a list of what Yak can use and what is "Off for public repos". Connection names in it come from your active connections. A turn without connections shows a line above the message box that says why. In a thread that was started from outside, such as by a Sentry alert, Slack, Linear, email or an automation, a person with write access to the repo can press **Turn on** there. The line then says who turned them on, and **Turn off** ends it.
- A card when Yak needs something that is off. "Add details" puts the cursor in the message box, so you can give Yak the text it needs.
- In Slack and Linear, one sentence in the first reply that says the repo is public.
- On the Changes panel, the button reads "Open public pull request".
- The pull request starts with what changed. Its last line names the GitHub login of the person who started the work and links to the Yak project, with no link to the thread.

## A job with a private and a public repo

A thread that works in a private repo can read a public repo, but it cannot write to one with git or `gh`. Add the public repo with the role Context. When the job needs a change there, Yak starts a sub-thread for it. That sub-thread is limited. The main thread and the private parts work as usual.

- Two public repos never share a thread. Start one thread for each.
- If you pick a public repo first and a private one second, Yak makes the private one the primary.
- A limited thread works in no other repo, and neither do its sub-threads. It can start a [separate thread](sub-threads.md#a-sub-thread-or-a-separate-thread) in another repo, also a private one, when you ask for it. Yak can suggest the repo. You must be able to open that repo on GitHub. The new thread gets the access of its own repo, and nothing comes back to the limited thread.
- A limited thread can send a message to a thread outside its stack, also one in a private repo, when you ask for it. You must be able to steer that thread yourself. Its sub-threads message only their parent.

See [Multi-repo threads](multi-repo.md) and [Sub-threads](sub-threads.md).

### What goes to the repo

Text that the main thread writes for the public sub-thread goes there at once: the brief, a message, an answer to its questions and the text of a new try after a failed joint test. Nobody has to approve it. Yak tells Claude to leave private facts out of these texts, and adds no name of a person or of the main thread, but nothing checks what Claude wrote. The first line of the brief becomes the title of the public pull request.

To read the briefs before anything starts, ask Yak to show you the plan first. Nothing starts until you select Start.

The joint test runs the code of the public part in the sandbox of the private thread, so read what the public part changed before you start it.

Results that come back from the sub-thread are marked as information, not instructions.

## When a repo becomes public

If a private repo turns public on GitHub, Yak stops the open threads that work in it with private access. A stopped thread keeps its sandbox, and its GitHub tokens are taken back. Start a new thread to go on. Nothing is pushed or deleted.

Other threads that list the repo as an extra with the role Changes keep it as Context. Its tokens leave their sandboxes, and its previews are taken down and built again clean on the next visit or push.

## What Yak does not protect against

- **The internet is open.** A sandbox can reach the internet, so a trick that gets through could still send data out of a private thread.
- **A Sentry alert thread reads Sentry before a person looks.** Strangers can shape the text of an error. A trick in it could make Yak read other issues that the shared Sentry account can see, also of private projects. Use a Sentry account for the connection that sees only what may reach a public repo thread, or allow fewer of its tools.
- **Text a person sends can end up in public.** The request itself can hold private text, for example an issue tracker ticket or a Slack thread about the public repo. It goes into the limited thread as written. Teleport brings the whole local conversation too. A later turn in the same repo that no person asked for can read such a thread, because Yak cannot tell which text a person brought is private.
- **Text of another thread can end up in public.** A thread in a public repo can read threads of private repos. Yak tells Claude to keep private text from them out of commits, branches and pull requests, but nothing checks that. The same goes for the brief and the messages that a private main thread writes for its public sub-thread. Read the diff and the pull request text before they go out.
- **A private thread can read public content.** A result from a public sub-thread can carry a trick written by an outsider. The trick could make the main thread write something private into its next message to that sub-thread, and nobody reads that message first. Review what comes back.
- **A separate thread in a private repo starts from text that Claude wrote.** Yak checks that a person wrote the message of the turn and can open the repo, but only instructions tell Claude to start the thread you asked for. A trick in a public issue could make it pick another repo or write something else in the request. The new thread has private access and starts at once, so read its first message. The same goes for a message to a thread in a private repo: that thread starts to work on it at once, so read it there. It cannot approve anything in your name.
- **The branch is public from the first push.** The branch and its commits are visible to everyone before anybody opens the pull request. Read the diff before Yak pushes, and again before you open the pull request.
- **The sandbox holds your Claude account credentials**, as every sandbox does.
