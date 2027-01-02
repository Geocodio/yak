# Dashboard pages

A short tour of the dashboard pages that other docs do not explain. Threads have their own page: see [Threads](threads.md). Every signed-in user can open every page below except People, Limits, Dataset logins and Check rules, which are for Yak admins, and sees there what belongs to the repositories that they can open on GitHub (see [Repositories](repositories.md#who-can-see-a-repository)). On the other pages, the only admin-only controls are the Yak accounts, the account of team work (see [Routing](claude-accounts.md#routing)) and the Awake share cards, which are limited to Yak admins (see [Claude accounts](claude-accounts.md)), and every change on Skills and Connections.

The icon rail on the left has Threads, Reviews, Ideas, Automations and Observations at the top and Settings at the bottom. Settings holds every other page: repositories, reviews, previews, costs and health are there too.

On a phone, a bar at the bottom edge takes the place of the rail, with **Threads**, **New thread**, **Reviews** and **More**. **More** opens a drawer with Reviews, Ideas, Automations, Observations and the settings, and a tab for the threads. Tap the tab of the page you are on to go back to its top. A thread uses the whole screen, so it has no bar: the button at the left of its header opens the drawer.

## Home

`/` is home. The house icon in the rail opens it, and so does `G H` or **Home** in the palette. On a phone the **Threads** tab does. The yak at the top left opens your [conversation with Yak](ask-yak.md), and **Threads** in the rail only shows or hides your thread list. At home you start a new thread. On a phone, home is your list of threads as soon as you have one, and **Linear tickets** under **More** opens your tickets on the new thread page. If you have not connected GitHub yet, home first asks you to connect your GitHub account, because Yak shows you the repositories that you can open there. On a new installation a checklist follows (Add a repository, Add a Claude account, and an optional Connect a channel). Otherwise you get the new thread form. A slim setup bar above the pages says what is left for you: connect your own Claude account, set up [Teleport](teleport.md), replace a token that stopped working, or (for admins) add the shared Yak account. You can dismiss the neutral reminders.

When Linear is connected, your tickets stand beside the form, or under it on a narrow screen. See [Start from a ticket](channels.md#start-from-a-ticket).

## Reviews

`/reviews` lists every open pull request of the repositories that you can open on GitHub, made with Yak or not. Pull requests from forks are left out. A number on **Reviews** counts the ones under **Asked for your review**.

It opens on **For me**, which has two parts:

- **Asked for your review**: you are a requested reviewer on GitHub. A pull request that Yak opened under its own account with you as the assignee shows here too. After your review it comes back when somebody asks you again, and, unless you approved it, after new commits.
- **Self-review**: pull requests that you opened on GitHub, also when Yak wrote the code, grouped by the next step.

Click the title to pick another view (**Self-review**, **Nobody assigned**, **Assigned to others**, **Reviewed by me**, **All open**), to filter by repository, author, state or Yak's check, to group and order, and to save the result as a view of your own. A row opens the review page of the pull request.

The list follows GitHub through its webhooks. Yak reads a repository it has not read yet when you open the page, and every repository once a day. Connect GitHub to see it.

## Command palette and keyboard shortcuts

The command palette runs actions, jumps to pages and finds threads, repositories, pull requests and pages of these docs from one input.

### Open it

- Press `Cmd+K` on a Mac or `Ctrl+K` elsewhere. Press it again to close the palette.
- Select the search icon button beside **New** at the top of the thread list in the sidebar.
- On a phone, tap the search icon at the top of **Threads**. In a thread, open the drawer first.

### The empty palette

With nothing typed, the palette lists every action that can run now, in groups. The group for the page you are on comes first (for example **This thread**), then **Create**, **Go to**, **View**, **Settings**, **Look** and **Help**. Threads, repositories, pull requests and docs do not appear until you type. Your [conversation with Yak](ask-yak.md) is the first row.

### What typing finds

- **Actions and pages**, by label and by keyword. Typing `terminal` finds **Show terminal**. Typing `ssh` finds the SSH keys page.
- **Threads**, open and closed, sub-threads included, by title, repository or branch.
- **Repositories**, by name.
- **Pull requests**, by exact number (with or without `#`, so `#812` and `812` both work), by thread title or by repository.
- **Docs**, by the full text of every page. Other forms of a word match too, so `teleporting` finds **Teleport**. Each page shows once, at the section that fits best, with the text that matched. The docs come last, so `Enter` still asks Yak when nothing else matches.

This search starts at two characters. You only see threads you are allowed to see, so a private thread of someone else never appears (see [Private threads](threads.md#sharing-and-private-threads)).

Ranking remembers what you pick. An action or result you chose before moves up among equal matches. The memory lives in this browser only. It is not shared with other browsers or people.

### Results

- `Enter` opens a thread or a repository. On a pull request it opens the pull request on GitHub in a new window, and on a docs page it opens that section in a new window.
- `Tab`, or the **More** button on the row, lists the actions of that result. For a thread these include opening the preview, opening the pull request and copying the branch name or link. For a repository they include **New thread in this repository** and **Open on GitHub**. Hotkeys do not apply to these actions.
- `Backspace` on an empty input goes back one step.
- `Esc` closes the palette.

A repository that is turned off still appears in search. It does not offer **New thread in this repository**, because the new thread dialog lists only active repositories.

### Start a thread from the palette

Type `new`, `create`, `start` or `spawn` followed by text, for example `new fix the login redirect on website`. **New thread** runs first, and `Enter` opens the New thread dialog with that text filled in as the description.

### Actions that cannot run now

An action that cannot run now stays hidden while the input is empty. Once you type something that matches it, the palette shows it disabled, with the reason. For example, **Next thread that needs you** says "Nothing needs you" when no thread waits on you, and **Show changes** says "This thread has no changes yet".

### Actions for the current page

Each page adds its own group. Actions marked "asks first" open a confirmation dialog above the palette. Nothing runs until you confirm. Cancel returns you to the palette.

| Page | Actions |
| --- | --- |
| A thread | **Show files**, **Show terminal**, **Show preview panel**, **Show subagents**, **Show feedback**, **Show changes**, **Show conversation**, **Toggle the overview**, **Go to the main thread** (on a sub-thread), **Open file** (a step that searches the repository and opens the file in the Files panel), **Open preview in a new window**, **Open pull request on GitHub**, **Copy branch name**, **Copy thread link**, **Open a pull request**, **Star thread** or **Remove star**, **Close thread**, **Delete thread**, **Stop the turn**, **Continue the turn**, **Focus the composer**, **Filter changed files** (when the changes list is open), **Add a sub-thread**, **Teleport to your computer** or **Teleport to Yak** |
| A thread you own | **Share**, which opens the Share dialog, and **Make private (only me)** on a thread the team can see |
| A thread with sub-threads that failed | **Take over a sub-thread**, **Split a sub-thread**, **Drop a sub-thread**. Each picks the sub-thread first |
| A repository | **New thread in this repository**, **Open on GitHub**, **Open the concerns** |
| Repositories | **Add repository** |
| The review of a pull request | **Find a changed file**, **Mark the file as viewed**, **Next file**, **Pick commits**, **Send the review**, **Ask a reviewer**, **Open this pull request on GitHub** |
| A PR check | **Open the pull request on GitHub**, **Re-run this check** |
| A deployment | **Open the preview**, **Destroy the preview** |
| SSH keys | **Add SSH key** |
| Claude accounts | **Add Claude account**, and **Add Yak account** for admins |

These ask first: **Make private (only me)**, **Close thread**, **Delete thread**, **Stop the turn**, **Take over**, **Split** and **Drop** on a sub-thread, and **Destroy the preview**.

Some thread actions follow the state of the thread. **Open a pull request** appears when you can drive the thread, it is open, it has changes and it has no pull request yet. It is disabled with a reason while the pull request is being opened ("The pull request is being opened") or waits for a co-owner ("Waiting for a co-owner"). **Stop the turn** says "No turn is running" when the thread is idle. **Open file** shows "Files are not available right now" when the sandbox is asleep and cannot list files.

### Who can see a thread

The palette can make a thread private, with **Make private (only me)**. It has no action that widens access. To let more people see a thread, use **Share**, which opens the Share dialog, and choose who there.

### The thread list

The sidebar opens on the tab that holds the thread you open (Mine, Everyone or Closed), highlights it, and scrolls to it once. A sub-thread is highlighted inside its main thread, and a build inside its idea. A thread without an owner that waits for a person is in Mine for everybody. If that is not the tab you had, a small note says so and **Back to Mine** (or the tab you had) takes you back. Choosing a tab yourself clears the note.

Each row starts with the icon of its state. Under the title, one line says what happens now: the step Yak is at, the question it asked you, or what your pull request waits for, for example "#854, ready for your review". A thread whose pull requests are merged is one line, with the number at its end. A bold title means that there is something new for you. A row with a color over its whole surface waits for you, and it is red when the thread failed.

A thread that you started from an idea stands under that idea, after a dashed line and the word **Builds**. Sub-threads have a solid line. The row of the idea says when a build needs you, as it does for a sub-thread. A build has a row of its own while its idea is not in the list, for example because the idea rests, when a filter fits the build and not the idea, and also when you star or snooze the build or search for it.

Hover a row, or move the keyboard focus to it, to see everything else: the full title and state, what the thread is for (a change, research or an idea), where it came from, its repository, its pull requests in merge order, and who can read it. To have some of that in the row itself, open the menu of the list and pick it under **Row details**. A repository there leaves out its owner, unless the list also holds a repository of the same name from another owner.

**Needs you** counts only what waits for you: a question to you, a repository question, a co-owner ask, an early warning, an access request, a blocked thread you own, and a failure that stayed after two tries in a thread you drive. Other failures show as a state on the row. Threads that failed with the same title become one row with a count. **Review** lists every open pull request, also those of closed threads.

### Keyboard shortcuts

Hotkeys do not fire while a dialog or menu is open. Only `Cmd+K`, `Cmd+J` and `Cmd+Shift+O` (`Ctrl` elsewhere) also work while you type in a field. Press `?` to open the full list in a dialog. Point at a button of the sidebar, or move the keyboard focus to it, to see what it does and its keys.

Keys written as `G H` are sequences: press `G`, then `H`. The second key must follow within one second, or the sequence starts over.

| Group | Keys | Action |
| --- | --- | --- |
| General | `Cmd+K` / `Ctrl+K` | Open the command palette |
| General | `Cmd+J` / `Ctrl+J` | Open or close your [conversation with Yak](ask-yak.md) |
| General | `?` | Keyboard shortcuts |
| General | `Cmd+Shift+O` / `Ctrl+Shift+O` | New thread |
| General | `[` | Toggle the sidebar |
| General | `G H` | Go to Home |
| General | `G L` | Go to your threads |
| General | `G V` | Go to Reviews |
| General | `G I` | Go to Ideas |
| General | `G U` | Go to Automations |
| General | `G B` | Go to Observations |
| General | `G W` | See what's new |
| General | `G ,` | Open settings |
| General | `G N` | Next thread that needs you |
| General | `G Q` | Next thread with a question for you |
| General | `G R` | Go to Reviews, outside a thread |
| Thread | `G P` | Open preview in a new window |
| Thread | `G F` | Show files |
| Thread | `G T` | Show terminal |
| Thread | `G C` | Show conversation |
| Thread | `G R` | Open pull request on GitHub |
| Thread | `G O` | Open all pull requests in merge order |
| Board | `G S` | Start the plan |
| Board | `G A` | Show the board |
| Board | `J` / `K` | Next row / previous row |
| Board | `Enter` | Open the row |
| Changes | `/` | Filter changed files |
| Review | `Cmd+P` / `Ctrl+P`, `T` | Find a changed file |
| Review | `V` | Mark the file as viewed |
| Review | `N` | Next file |
| Review | `Cmd+B` / `Ctrl+B` | Unified or split |
| Review | `Alt+E` | Show or hide all unchanged code |
| Review | `C` | Pick commits |
| Review | `I` | Show or hide comments |
| Review | `.` / `Esc` | Full window, and leave it |
| Review | click, then `Shift` + click | Select several lines |
| Review | `Cmd+Enter` / `Ctrl+Enter` | Save the comment |
| Review | `Cmd+G` / `Ctrl+G` | Suggest a changed line |
| Review | `Cmd+Shift+Enter` / `Ctrl+Shift+Enter` | Send the review |
| Review | `Q` | Ask a reviewer |
| Review | `Esc`, then `Tab` | Leave the terminal |

Keys inside the open palette:

| Keys | Action |
| --- | --- |
| `Enter` | Run the selected action |
| `Cmd+Enter` / `Ctrl+Enter` | [Ask Yak](ask-yak.md) and open the conversation |
| `Tab` | More actions for a result |
| `Backspace` | Go back one step |
| `Esc` | Close |

`G O` opens every open pull request of the thread and its sub-threads, one tab each, in merge order. If the browser blocks the extra tabs, the pull request list says so; allow pop-ups for Yak and press the button again. The Board keys work when the thread has a plan board. The Thread keys act on the thread you are viewing. They do nothing on other pages, and the row of an action that cannot run now is skipped.

## Ideas

The Ideas page (`/ideas`, the light bulb under Threads) holds the threads that work on an idea (see [Ideas](threads.md#ideas)). On a phone it is under **More**. Write one sentence in the box to start one. It runs on your default account and only you can see it. When it cannot start, the start form opens with your text.

- You see your own ideas and those that are shared with you or with the team. Ideas you asked to see again come first, then the others by latest activity, then the resting ones.
- A card shows the picture of the idea, its title and one state: Yak is working, it asks something, it rests, or when it was last touched. The card opens the thread.
- **Let it rest** in the card's menu puts an idea away until a day you pick or until you open it.
- **Let it go** takes an idea off the page and out of the thread list. Nothing is deleted. **Undo** is in the message that follows, and **Bring it back** is in the list of ideas let go at the bottom of the page. Writing in the thread also brings it back.

## Thread log

The thread log (`/threads/log`, "Thread log" in Settings under Insights) lists everything that channels and the dashboard asked Yak to do, one row per thread. It is a log: you start work from the thread list, not from here. Each task runs as a turn in a thread (see [Concepts](concepts.md)). Click **All threads** to filter by status, pull request, repository, source or who started it, to group by one or two of these or by last activity, to sort, and to choose the columns. **Needs a co-owner** under **Filter** lists threads waiting for a second person to approve. Your groups and columns are kept on your account. Open a row to see its logs, runs, cost and pull request on the thread, and to retry or cancel from there.

Old links to the task log and to `/tasks/<id>` redirect to the thread log or the thread. Setup runs and repository research runs are on the repository's Runs tab. The pull requests to review are under [Reviews](#reviews), and what Yak wrote about them is under Yak's comments.

## Code

The Code group of Settings holds Repositories, Yak's comments, Check rules and Deployments.

### Repositories

The repositories Yak can work on, with slug, name, CI system, setup state, base branch, status, default marker, task counts (total and last 7 days) and whether the check is on. Choose **Add repository** to add one. Click **All repositories** to filter by status, setup, check or CI system, and to group, sort and choose the columns. Open a repository to edit its settings, set your Claude account for it, re-run setup or turn it off. See [Repositories](repositories.md) and [Repository config](repo-config.md).

### Check rules

Admins only: when a pull request gets a deep check, and which specialists run it. A repository can override these on its own settings. See [Pull request checks](pr-review.md).

### Deployments

Every branch preview: repository, branch, status, last accessed and preview URL. Click **Active deployments** to include the ones that are gone, to filter by status or repository, and to group, sort and choose the columns. Open one to see its logs, hibernation settings and share link, and to rebuild or delete it. See [Previews](previews.md#branch-deployments).

### Review a pull request

`/reviews/<owner>/<repository>/<number>` has everything for one review: the description, the Linear issues and Yak's findings on the left, the walkthrough and the files on the right. Click a line in the code or in a text to write a comment.

The page opens on **App**, with [a running copy](previews.md#running-copies-for-a-review): your own copy of the pull request, at a case that shows the change. **Ask in the app** lets you pick a place there, to ask Yak or to comment. Under **Video** you can let Yak record one when the pull request has no walkthrough.

**Terminal** is a shell in the same copy, for example to run `docker compose exec` or an artisan command and see the result under **App**. The app stays open behind the tab. When the copy before this change runs too, you can switch to it, and the line above the shell always says which copy it is. Press `Esc` and then `Tab` to leave the terminal with the keyboard. See [A terminal in your copy](previews.md#a-terminal-in-your-copy).

- **Your comments on code** are in your pending review on GitHub, so you can go on in either place. Nobody else sees them before you send. Comments on the description, the issue, the video or the app stay in Yak and go into the text of the review.
- **Finish review** sends one review with your message and an outcome: comment, approve or request changes. It is posted as you, so [your GitHub account](#account) must be connected.
- **Viewed** marks are the same in Yak and on GitHub. When you come back after a review, Files shows only the commits since then.
- **Your own pull request** opens as a self-review. It is an offer: send what you found to Yak, or say that it is good and ask a reviewer or merge. Others do not see it.

### Yak's comments

Feedback on the comments Yak writes on pull requests. View all comments or the totals by reviewer. Click the title **All comments** above the table to filter by severity, category, repository, reviewer, scope or reactions, to group by pull request, severity, category or repository, and to sort and choose the columns. It shows how people rated each comment. Open a pull request to see its checks and **Re-run check**. See [Pull request checks](pr-review.md).

## Observations

What Yak starts by itself, in two tabs. **Open** has the threads that Yak started for an error, a CI failure or a broken preview, where you answer, claim and close them. See [Errors Yak works on](threads.md#errors-yak-works-on). **Timeline** has every decision, also the ones that led to no thread.

### Timeline

A timeline of what Yak noticed and what it decided, including the times it took no action. Each entry says what happened, the decision and the reason for it, and where a thread exists, how that thread stands. Entries of one day that repeat the same decision fold into one.

Open an entry to see the steps Yak ran in order and the one that ended them, what Yak saw (branch, commit, step, error) and what came of the thread.

Click **Everything** to filter by outcome, repository and source, or search. The summary of the last 7 days filters too: choose a day, a reason, or a thread result. Choose it again to take the filter away. The page refreshes every 30 seconds.

## Insights

The Insights group of Settings holds Analytics, Costs, Usage, Health, System and the [thread log](#thread-log).

### Analytics

Charts of how Yak performs over the last 7, 30 or 90 days, filtered by repository and source: funnel, throughput, time to PR, where the time goes, slowest runs, failures, runs by kind, tool usage, feature usage, webhooks, check quality and an event explorer. If the operator turned telemetry off (`YAK_TELEMETRY_ENABLED=false`), a notice says so and most charts stay empty.

### Costs

Spend by day, week or month, filtered by repository and source. Claude Code figures are estimates at API list price, not a bill, because subscription accounts cover them. A separate "API-billed spend" card shows real Anthropic API usage by Yak itself (for example repository routing and notification copy). The page also shows tasks, average cost and duration, success and clarification rates, PR merge rate, and walkthrough video renders. Questions to [Ask Yak](ask-yak.md) are a source of their own, for everyone together.

### Health

Live checks of everything Yak depends on, in two groups: System (queue worker, Redis, disk, sandbox host, Claude accounts, repositories, webhook signatures, video render, telemetry) and Channels (one check per channel). Checks run against the real dependency, so a full pass takes a few seconds. Choose **Refresh all** to rerun them, or refresh one row. Failing rows link to the matching docs.

### System

The machines that run Yak and its sandboxes, followed by queues, requests, traces, logs and errors for the installation. Every member sees it.

It opens on **Servers**:

- With one server, the page shows its memory, CPU and sandbox disk now, the charts over time, and the log of the machine.
- With [sandbox servers](setup.md#add-a-sandbox-server) added, the page lists all servers and draws one line per server in each chart. Open a server for its own values, charts and log.
- With more than one server, admins see **Thread routing** on **All servers**: how the new sandboxes of the last 24 hours spread over the servers, and the newest threads with the server each one went to. Select a thread to see why, with the places, CPU and memory of each server at that moment. Threads that wait for a server come first. Yak keeps 14 days.
- A server with templates shows how many are ready. Admins see the list, with the reason when a copy failed and **Try again**.
- Admins also see which sandboxes are awake, grouped by server when there is more than one.
- On a runner's page, admins turn on **Threads**, set its limits and [drain it](operations.md#drain-a-server).

The values at the top do not need telemetry. The charts and the logs do: they are off when the server config sets `TELEMETRY_ENABLED=false` or `TELEMETRY_UI_ENABLED=false`.

## Settings

Settings has five groups: Account, Agent, [Code](#code), Workspace and [Insights](#insights). Type in **Search settings** above the list to find a page or a section of a page, such as "budget" or "voiceover". Press `Enter` to open the first match, or `Esc` to see the whole list again.

### Account

- **Profile**: your name and email address, the Slack direct messages switch, "Email to Yak" addresses, your linked GitHub account and account deletion. See [Notifications](notifications.md).
- **Look**: your theme, your font and light or dark. See [Look](#look).
- **GitHub account** (a card on the Profile page): connect your GitHub account so pull requests Yak opens from your threads list you as the author. Yak also uses it to check your write access when you approve a change that needs a co-owner. If the card says Reconnect needed, reconnect once.
- **Claude accounts**: the accounts Yak runs your threads on. See [Claude accounts](claude-accounts.md).
- **Devices**: the computers you paired with `yak login`, with a **Revoke computer** action for each, and an install command to add another one. See [Teleport](teleport.md).
- **Notifications**: push on and off, the four toggles and your devices. See [Notifications](notifications.md).
- **SSH keys**: the keys that can open a shell in the sandboxes of threads you drive. Yak trusts the public keys of your linked GitHub account and you can add extra keys. See [SSH](ssh.md).
- **1Password**: the vault Yak may ask you for keys from. See [Keys and logins](keys.md).

### Look

A look is yours alone. It is saved on your account, so it is the same on all your devices, and your teammates keep their own.

- **Theme**: Yak has a light and a dark version. Every other theme is one palette that looks the same whatever your computer says.
- **Light or dark** counts for the Yak theme. **Font** counts for every theme.
- Picking on the page tries the look in this tab only. **Keep it** saves it, **Go back** or a reload brings the old one back. **Reset everything** goes back to the start, with **Undo**.
- The command palette has a **Look** group. A theme picked there is saved at once, with **Undo**.
- Add `?look=classic` to any address to open that page without your look. Nothing stored changes.

### Agent

- **Prompts**: the prompt templates Yak builds sessions from. Pick one, edit it, preview it against sample data, view saved versions and reset it to the shipped default. See [Prompting](prompting.md).
- **Skills**: Claude Code plugins installed for Yak sessions. Filter by All, Installed, Bundled or Available, search, install from a URL or path, update or uninstall, and add or refresh plugin marketplaces. Only an admin can change something here.
- **Connections**: tools and data Yak reads in threads, with who may use each, whose account it uses, what it may do, sensitive data and the last uses. See [Connections](connections.md). Below the list, **Servers outside connections** shows the tool servers available to Yak sessions, with their source and status. An admin can remove a server here that was added with the command line tool. Servers that come from a plugin or the deploy config cannot.
- **Video walkthroughs**: how the walkthrough attached to each PR looks: fonts, logo, progress bar and, when `ELEVENLABS_API_KEY` is set, voiceover. Changes apply to the next render. See [Video walkthroughs](video-walkthroughs.md).

### Workspace

- **Linear**: connect Yak to your Linear workspace so comments and issue updates post as the Yak app. Shows the workspace and when the access token expires, and lets you connect, reconnect or disconnect. See [Channels](channels.md).
- **People** (admins only): everyone who has signed in, with a role of Admin or Member. Admins change roles here. Nobody changes their own role, and an admin set in the server config is locked. See [Claude accounts](claude-accounts.md#admins).
- **Channels**: Slack, Linear, Sentry, email, GitHub and Drone CI with their status, a Required badge on GitHub and a link to the setup docs. The email row shows the address to forward mail to. See [Channels](channels.md).
- **Limits** (admins only): how much Yak runs at once, how long things are kept and how much it may spend.
- **Automation limits**: the limits that automations follow, and your daily digest. See [Automations](automations.md).
