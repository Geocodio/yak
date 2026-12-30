# Claude accounts

A Claude account is the credential Yak uses to talk to Claude. Every thread runs on exactly one account, for its whole life. Reviews, observations and repository setup run on the account an admin routes them to. Add your own account so your work counts against your plan, and read this page when a thread shows "Usage limit reached" or "Token problem".

Yak opens pull requests for human review and serves previews. It never merges on its own and never deploys, whichever account it runs on.

## Your accounts and Yak accounts

There are two kinds of account owner.

| | Your account | Yak account |
|---|---|---|
| Who can add it | Anyone who signs in to Yak | Yak admins only |
| Who can use it | Only you. An admin can route team work to their own account or make it the fallback (see [Routing](#routing)) | Everyone, when they pick it on the new thread page |
| Who replaces or removes it | You | Yak admins |
| Used for | Threads you start | Team work without another route, people with no account of their own, and the [fallback](#fallback-account) |

Admins manage the Yak accounts (see [Admins](#admins)). Anyone else sees them marked **Shared** and can read them but not change them.

There are two secret types:

- **Setup token**: uses your Claude subscription. Run `claude setup-token` on your own computer and copy the token it prints. Usage counts against your plan.
- **API key**: a key from the Anthropic Console. Anthropic bills each turn as it runs. Yak sets no spending cap on API keys, so set limits in the Anthropic Console.

## Add an account

1. On your own computer, run `claude setup-token` and copy the token it prints. For an API key, copy the key from the Anthropic Console.
2. Open Settings > Claude accounts and choose **Add account**. (Yak admins use **Add shared account** for a Yak account.)
3. Paste the secret into the one box. It takes a setup token or an API key, and Yak detects which one it is. Line breaks and spaces from your terminal are removed for you.
4. Give the account a name and choose **Connect**.
5. Optionally open **Model, icon and colour** before you connect (table below).

![The Connect your Claude account dialog with the token box, name and Model, icon and colour fields](screenshot-claude-account-add.png)

| Field | What it does |
|---|---|
| Paste the token it prints. | The secret. Yak shows whether it is a setup token or an API key, and never shows the secret again, not even to you. |
| Name | How you tell accounts apart, for example "Personal" or "Acme work". Setup tokens carry no email or organization, so the name is the only label. For a Yak account, everyone who can use it sees the name. |
| Default model | `opus`, `sonnet` or `haiku`. Used when nothing more specific picks a model. Under **Model, icon and colour**. |
| Make this my default account | Your default for every repository without its own setting. It is ticked when you have no default yet. Not shown for Yak accounts. Under **Model, icon and colour**. |
| Icon and color | Shown next to the account in the thread list and in pickers. Under **Model, icon and colour**. Change them later under the account's menu, **Edit name and appearance**. |

When the account is connected, the dialog confirms it and offers to set up [Teleport](teleport.md) if you have no paired computer yet.

### The shared Yak account

Admins add the shared Yak account the same way, from Settings > Claude accounts > **Add shared account** (a new install also shows it in the setup bar). The first usable Yak account you add becomes the default for team work.

Use a Claude seat that belongs to the team, not your personal one. `claude setup-token` only prints a token and leaves your own Claude login alone, but its sign-in page uses your browser's current Claude session. Copy the page's address into a private browser window and sign in to the team seat there. To run the command on the Yak server instead, see [Setup](setup.md#first-sign-in).

Before saving, Yak checks the secret with a one-word test message on Haiku ("Sending a one-word test message on Haiku..."). If Claude rejects it, nothing is saved and the dialog shows the reason. A setup token is marked to expire one year after you add it. The account's card shows the date. Yak sets no spending cap on an API key.

## Which account a thread uses

When a thread starts, Yak uses the first of these that applies:

1. The account you pick under **Runs on** on the new thread page. It must be yours or a Yak account. The pick is for that one thread. The menu shows how much of its 5-hour and weekly limit each account has used, by its last turn in Yak.
2. The account you set for that repository under "Your Claude account for this repo" on the repository's page.
3. Your default account.
4. A shared account: the one this repository has its own Observations route to, else the default Yak account.

Yak skips any account that is not usable (invalid, expired) and never uses another person's account. Threads that nobody started, such as Sentry alerts and flaky tests, run on the account of the **Observations** route. A thread started from Slack, Linear or email uses the account of the person who started it.

Every turn of the thread runs on this account, including turns sent by other people. The thread keeps it until a person switches it. Yak never switches a thread that already ran by itself.

### Switch the account of a thread

Everyone who can send messages in a thread can move it to one of their own accounts or to a shared one. Click **Change** under **Runs on** in the side panel. The menu shows how much of each account's limits is used. An account that is at its limit or needs a new secret cannot be picked. From 90% of a limit, the panel shows a warning.

When the thread stopped at a usage limit or because of its token, the notice has the button **Switch to <account> and continue**. It also continues the turn that stopped.

What happens on a switch:

- The branch, the files and the messages stay. The conversation shows who switched. Other people see a personal account only as, for example, "Jane's account".
- A turn that is running ends on the earlier account. The next turn uses the new one. If the running turn reaches the earlier account's limit, Yak continues it on the new account.
- Open sub-threads on the same account move too. Sub-threads on another account stay there.
- Claude reads the whole conversation again on the new account, once. That uses more of its limit than a normal turn.
- Subagents that still work in the background stop when the next turn starts.
- Claude can refuse to open the conversation when the new account belongs to another organization. Yak then starts a new conversation with a copy of the last messages, and says so in the thread.

If no account resolves at all, the task fails with "No Claude account is available. Ask an admin to add a Yak system account."

**Runs on** shows the account of the repository you select, and switches when you select another one. A thread with several repositories uses the account of the primary one. When a repository in the thread is set to another account, the form says so and offers that account. You can still start the thread.

### Model

The model follows a similar order:

1. The model you pick on the new thread page.
2. The model you set for that repository, when the thread runs on the account you set for that repository.
3. The account's default model.
4. `YAK_DEFAULT_MODEL` (default `opus`).

### Per repository

On a repository's page, "Your Claude account for this repo" sets your own account and model for that repository. Only you see and use it. **Team work** shows the routes of that repository, the same ones as in [Routing](#routing). See [Repositories](repositories.md).

## Routing

The **Routing** table under Settings > Claude accounts says which account runs each kind of work, per repository.

| Column | Work | Who sets it | Which accounts |
|---|---|---|---|
| Reviews | Fast and deep reviews of pull requests | Admins | A Yak account, or the admin's own |
| Observations | Threads Yak opens by itself, such as Sentry alerts and flaky tests | Admins | A Yak account, or the admin's own |
| Setup | Repository setup | Admins | A Yak account, or the admin's own |
| Your threads | Threads you start | You | Your own, or a Yak account |

The first row, **All repositories**, is the default. A repository follows it until you give the repository its own route. Without any route, team work runs on the default Yak account.

There are two ways to change a route:

- Click the account in a cell and pick another one. **Same as all repositories** removes the route.
- Click an account card, then click every cell that account must run. Choose **Done** when you finish.

Each change saves at once, and the message offers **Undo**. The amounts are the recorded cost of the last 7 days.

When an admin routes work to their own account, only that work runs on it. Nobody else can pick the account for their threads. Other people see it as, for example, "Jane's account", without its name, usage or cost, here and in threads and reviews. A thread that Yak opened on it keeps it, also when a teammate replies.

### When a routed account stops

Team work moves to another account by itself only when an admin chose a [fallback account](#fallback-account), and only at a usage limit. Otherwise, and always when the account needs a new secret, the work stops and Yak tells you:

- The owner gets a notification, once per limit. For a Yak account, the admins get it.
- The `Yak review` check on the pull request says that the review stopped, and when the limit resets.
- The Claude accounts page shows a banner with the work that stopped.

From the banner you can:

- Choose **Use <shared account> until the reset**. Reviews, observations and setup of that account run on the default Yak account until then. Threads you started stay on your account.
- Choose **Change account** to move all its team work for good.
- Choose **Replace secret**, when the secret is the problem.

Stopped reviews do not run again by themselves, except when the fallback account takes over. When the account can work again, or another one stands in, choose **Run N reviews**, or comment `/yak review` on the pull request.

### Fallback account

Under **Fallback for team work** on Settings > Claude accounts, an admin can choose an account that takes team work while another account waits for its usage limit: a shared one, or one of their own. It is **Off** until you choose one. There is one fallback for all repositories, so choose an account that may run the work of each of them.

Your own account as the fallback takes only reviews, observations and setup. New threads of people without their own account, automations of the team and threads from channels wait for the reset instead. Other people see it as, for example, "Jane's account", and whether it can take work, but not its name or usage.

When an account that runs team work reaches its limit, the fallback covers it until the reset. That is every shared account, and every account that team work is routed to. Yak then:

- runs reviews, observations and setup of that account on the fallback,
- starts new threads that Yak opens by itself on the fallback, and on a shared fallback also those of an automation set to a shared account and new threads of people without their own account,
- runs the reviews that stopped on that account again,
- moves the threads that Yak opened and that still wait for their first turn (for the account, a sandbox or their repository) to the fallback.

Every thread that already ran a turn waits for the reset, unless a person [switches its account](#switch-the-account-of-a-thread).

The fallback never takes over a thread on a person's own account, or on a shared account that the person picked. The fallback has no fallback of its own, and it takes nothing over while it is at its own limit.

**Stop using** in the banner sends the work back to wait, until that limit resets. **Use <fallback> until the reset** starts it again.

## Turn limit per account

Each account runs at most 1 to 64 turns at once (default 16). To change it for one account, open its menu, choose **Edit name and appearance** and set **Concurrent turns**.

A turn that arrives when the account is full waits. The thread shows **Waiting for the account** with your place in line ("You are number 2 in line"). Your message is saved, nothing needs doing, and the turn starts when a slot frees up.

**Deep reviews at once** in the same dialog limits how many [deep reviews](pr-review.md#deep-review) run on the account at the same time (1 to 64, default 2). Several at once can use up a 5-hour window in minutes. Others wait and start by themselves. Raise it for an account with higher limits.

## Usage limits

Claude can reject a request in two ways, and Yak treats them differently:

- A **usage limit** (HTTP 429 with the `usage_limit_reached` error) means the account has used its plan or quota for now. Yak blocks the thread.
- A **short rate limit** (a 429 without that error) is a brief slowdown. Yak does not block anything and the turn carries on.

When an account has used 90% of its weekly limit, Yak warns its owner once for that week, or the admins for a Yak account: a push notification, an email and, if Slack direct messages are on, a Slack direct message. The warning says when the limit resets and, when there is a fallback account, that team work moves there.

When an account hits a usage limit:

1. Yak interrupts the running turn. It ends as failed and is not replayed.
2. The thread shows the notice **Usage limit reached** and the status **Token problem**, with the reset time ("Resets at 3:40 PM, in 41 minutes"). Yak uses the reset time Claude reports. If Claude reports none, Yak assumes `YAK_THREADS_USAGE_LIMIT_FALLBACK_MINUTES` minutes (default 60) from the hit.
3. Every thread on that account is blocked, not only the one that hit the limit.
4. Yak tells people:
   - The account owner gets a push notification, an email and, if Slack direct messages are on, a Slack direct message: `Claude account "Personal" hit its usage limit. It resets in 41 minutes.` For a Yak account, the admins get it.
   - The person who last drove the thread gets the same message, and a "Needs you" push for the thread (see [Notifications](notifications.md)).
   - Yak sends each of these once per account (and once per driver) per episode of up to six hours, however many threads are blocked.
5. You can wait, choose **Check again** if you know the limit was reset early, or choose **Switch to <account> and continue** in the notice (see [Switch the account of a thread](#switch-the-account-of-a-thread)).

Claude can reset a limit before the time it reported. Yak sends a tiny test message on each account at its limit every 15 minutes, and at once when you choose **Check again**. If Claude answers, Yak treats the limit as reset and ends any cover of the account.

When the reset time passes or a check succeeds, Yak lifts the block on every thread of that account. The turn that hit the limit does not start again by itself. What happens next depends on what is waiting:

- A message you sent while the thread was blocked is saved. Yak starts it after the block lifts, so Claude reads it after the reset.
- A task from a channel (Slack, Linear, Sentry, email, GitHub) that tries to start on a blocked account is held and tried again every five minutes until the block lifts.
- If nothing is waiting, send a message in the thread to continue.

## Invalid and expired tokens

If Claude rejects the token (HTTP 401), Yak marks the account **Needs a new secret**, blocks its threads and tells the owner. Threads show **Token problem**. The owner sees "Your token stopped working" and a link to Settings > Claude accounts. Everyone else on the thread sees "<Owner>'s token stopped working" and can switch the thread to another account. Yak never does that by itself, because it would quietly bill someone else.

When a setup token reaches its expiry date, Yak marks the account **Expired** and the thread shows "Your token has expired". Yak warns the owner once, 14 days before the date (Slack direct message and email, "Claude account ... expires soon. Replace its token before it stops working"), and the account row shows an "Expires in N days" badge.

To fix either problem, open the account and choose **Replace secret** (see below). When the new secret passes the check, Yak lifts the token block on the account's threads right away.

## Block reasons

A blocked thread shows one notice above the message box. These are the reasons that relate to accounts and capacity:

| Status pill | Notice | Meaning | What to do |
|---|---|---|---|
| Token problem | Usage limit reached | The account hit a usage limit. | Wait for the reset time, choose **Check again** after an early reset, or switch the thread to another account. |
| Token problem | Your token stopped working / Your token has expired | Claude rejected the token, or it passed its expiry date. | Replace the secret under Settings > Claude accounts, or switch the thread to another account. |
| Token problem | "<Owner>'s token stopped working" / "has expired" | The same, on someone else's account. | Ask the owner to replace it, or switch the thread to another account. |
| Waiting for the account | Its place in line for the account | The account already runs its maximum number of turns. | Nothing. The turn starts when a slot frees up. |
| Waiting for a sandbox | Its place in line for a sandbox | All sandbox slots are in use. | Nothing, or open a thread from the list and stop it. See [Threads](threads.md). |
| Token problem | A credential was exposed | A secret appeared where it should not, so Yak stopped the thread. | Replace the secret and ask an admin to check the thread. |
| Rebuild failed | Rebuilding the sandbox stopped | The sandbox could not be restored. | Retry from the notice. See [Threads](threads.md). |

## Budgets and the runaway guard

Two older budget settings still exist. They apply to Yak's own cost checks, not to the usage of your Claude account:

| Setting | Default | What it gates |
|---|---|---|
| `YAK_DAILY_BUDGET_USD` | 50 | Before a task starts a run, a retry, a research run or a follow-up from a channel, Yak compares the cost recorded for today (see Costs in [Dashboard pages](dashboard.md)) with this limit. At or over it, the job fails with "Daily budget of $50.00 exceeded". It never stops a turn that is already running. |
| `YAK_MAX_BUDGET_PER_TASK` | 5 | A cost cap, in US dollars, for one repository setup run or one PR review run. Thread turns do not use it. |

To stop a single thread turn that runs too long, Yak has a separate runaway guard based on steps and time. See [Threads](threads.md).

## How your token stays safe

The agent in a sandbox has full control of that sandbox, so Yak never puts your real token there.

- Your token stays on the Yak host, stored encrypted.
- Each running thread gets a random stand-in. It works only from that thread's own sandbox, only for requests to Claude's message API, and only while the thread is alive.
- A small proxy on the host swaps the stand-in for the real token on each request.

## Teleported threads

When you teleport a thread to your computer, Yak runs no turns on it. Turns you run there use your local Claude login, not the thread's Claude account. When you teleport it back, the thread keeps its account (or gets one by the order above if it had none). See [Teleport](teleport.md).

## Rotate and remove

- **Replace secret**: open the account, choose **Replace secret** and paste a new one. Yak checks it the same way as when you add it. If the check fails, the old secret stays.
- **Remove account**: open the account's menu and choose **Remove account**. The secret is deleted and cannot be recovered. Resting runners on it end. Threads keep their history, are blocked, and their owner starts a new thread on another account to continue. Work that was routed to it follows the **All repositories** row again, or the default Yak account.

Only the owner of an account can replace or remove it. Admins manage the Yak accounts. Admins also see an **Awake share** card on this page with how many sandboxes each person has awake.

## Admins

The first person to sign in to a new Yak is its admin. Admins manage the Yak accounts. They also promote or demote other people in Settings > People, which only admins can open. A role change applies at once. Nobody can change their own role, and an admin who comes from the server config shows as "Set in server config" and cannot be changed there.

`YAK_SYSTEM_ACCOUNT_ADMIN_IDS` is an optional server setting. It takes a comma-separated list of user ids that count as admins whatever the stored role says. When it is set, the first person to sign in is not made an admin automatically.
