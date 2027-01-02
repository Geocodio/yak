# Previews

A preview is a running copy of the app that you open in a browser to see what Claude changed. Yak serves previews so you can review work without checking out a branch. It does not deploy to production.

Yak has two kinds of preview.

| | Thread preview | Branch deployment |
|---|---|---|
| Runs in | The thread's own sandbox | A separate container per pull request branch |
| Shows | The work as it happens, before any pull request exists | The branch of an open pull request |
| Where you open it | The Preview panel on the thread page | The "View deployment" button on the pull request, or the Deployments page |
| Enabled by | `.yak/preview.yml` in the primary repository | The "Branch deployments" setting on the repository |
| Address | `t-<random>.<host>`, and `t-<random>--<app>.<host>` for each extra app | `<repo>-<branch>.<host>`, and `<repo>-<branch>--<app>.<host>` for each extra app |
| Wakes on | Opening the panel or the address | The first request |

## Thread previews

A thread preview runs the app's dev server inside the thread's own sandbox, so it shows Claude's uncommitted work as it happens.

### Requirements

The primary repository needs a `.yak/preview.yml` that says which port the app listens on, how to start it (`cold_start`) and which path answers when it is ready (`health_probe_path`). See [Repository config](repo-config.md#previewyml) for every key. Only the primary repository is read. Extra repositories of a [multi-repo thread](multi-repo.md) do not contribute.

If the file is missing, the panel says "Tell Yak how to run this app" with a sample file and an "Ask Yak to add it" button. If the file has errors, the panel says "The preview file is not valid" and shows what is wrong.

### Open the preview

Select Preview in the thread header. The panel is an embedded view of the app with a toolbar:

- A path field, to open another page of the app.
- A reload button and an "Open in a new tab" button.
- A width switch: "Phone width, 390 px", "Tablet width, 768 px" and "Full width". The switch is hidden on small screens.

When a thread has Implement or Mockup sub-threads with a sandbox, the panel shows a tab for each, so you can preview the sub-thread's own work. See [Sub-threads](sub-threads.md).

![The Preview panel showing an app, with the path field and width switch](screenshot-thread-preview.png)

### Waking a preview

A preview wakes when you open it. Yak answers at once and wakes it in the background. While it is not ready, the panel shows the steps and opens the app on its own once it answers, so you can leave the tab.

1. Wake the sandbox. Shown when the sandbox was paused to save capacity.
2. Start the dev server. Yak runs the `cold_start` command.
3. Wait for the app to answer on the manifest's port.

A sandbox woken for a preview counts toward the awake limit (8 host-wide, 4 per person by default). If your slots are all in use, the panel says "Waiting for a free sandbox" and starts as soon as one frees up.

| Panel shows | Meaning | What to do |
|---|---|---|
| Waking your preview | The sandbox is waking. | Wait. |
| Starting the dev server | `cold_start` is running. | Wait. The panel shows the dev server output. |
| Waiting for a free sandbox | You are at your awake sandbox limit. | Wait, or stop another thread. |
| The app did not answer | The dev server started but the app did not answer on its port. | "Try again", "Ask Yak to fix it", or "Edit .yak/preview.yml". |
| The sandbox was removed | The sandbox was destroyed after a long time without use. | "Restore preview", if you can drive the thread. |
| This thread is closed | Closed threads do not run a preview. | Start a new thread. |
| This thread runs on your computer | The work and dev server are on your computer. | Run the app there, or [teleport](teleport.md) the thread back to Yak. |

### When the page does not show

The panel says why a page does not show, so you do not have to guess at a white panel.

| Panel shows | Meaning | What to do |
|---|---|---|
| The app is not answering right now | The dev server stopped answering, for example because it restarts. | Wait. The page tries again every 2 seconds, and Yak starts an app that is down. |
| Waiting for the app to answer | The page has not finished loading after 10 seconds. | Wait, or select "Reload". "Dismiss" closes the card when the page is already usable. |
| The app shows an empty page | The page loaded, but nothing is on it. The card shows the first error in it. | "Ask Yak to fix it". |
| *A site* does not allow this | The app went to a site that refuses to be shown inside another page, such as a sign-in page. | Open the preview in its own tab and sign in there, then come back and reload. |
| The preview could not load | The connection failed. The card shows the error code. | "Try again". |

The last two show in [Yak for Mac](mac-app.md) only, because a browser does not tell Yak why a frame failed. In Yak for Mac, the preview's own tab opens inside the app. The empty page card needs [notes on the running app](threads.md) turned on for the install.

### Safari

Desktop Safari blocks the sign-in that a preview needs inside a frame. The panel shows "Open the preview in a new tab" instead, and the preview works the same in its own tab. iOS Safari shows the frame. Operators can turn the fallback off with `YAK_THREADS_PREVIEW_SAFARI_FALLBACK`.

### Timeouts

Traffic to a preview keeps its sandbox awake. A sandbox that had a preview request in the last 5 minutes (`YAK_THREADS_PREVIEW_ACTIVITY_MINUTES`) is not paused for being idle. After that the normal idle pause applies. See [Threads](threads.md).

## Branch deployments

A branch deployment is a container Yak runs for the branch of an open pull request, so a reviewer can click through the change. Turn it on per repository with the "Branch deployments" switch in the repository's **Previews** section.

### What you get

- A unique address per branch, `<repo>-<branch>.<host>`.
- An isolated container per branch, with its own database and files.
- A "Deployments" entry on the pull request with a "View deployment" button.
- An update on every push to the branch.
- A teardown when the pull request closes or merges, or the branch is deleted.

### Lifecycle

1. A pull request opens on a repository with branch deployments on.
2. Yak creates a container from the repository's template snapshot and checks out the pull request head.
3. A reviewer opens the preview. If it is idle, the request is held for a few seconds while the container wakes.
4. Each push updates the preview in place. If the container is hibernated, the preview is marked to refresh on its next wake. A push that arrives while the preview starts is applied as soon as the start ends. A push to a failed preview rebuilds it from the template at the new commit.
5. After 15 minutes without traffic the container hibernates (`YAK_DEPLOYMENTS_IDLE_MINUTES`). The next request wakes it.
6. A preview nobody has opened for 7 days is destroyed (`YAK_DEPLOYMENTS_DESTROY_DAYS`), whatever state the pull request is in.

How long the first request takes: a new deployment up to about 2 minutes, a warm one under a second, a hibernated one 5 to 15 seconds. A loading page shows while a slow boot finishes.

### Long-lived branches

A branch whose name starts with `release/` is long-lived (`YAK_DEPLOYMENTS_RELEASE_BRANCH_PREFIX`). It hibernates after 3 days of inactivity instead of 15 minutes (`YAK_DEPLOYMENTS_LONG_LIVED_IDLE_MINUTES`, 4320) and is not destroyed by the 7-day idle sweep.

You can change this per deployment in the Hibernation card on the deployment page. Turn on "Keep this branch long-lived" and set a "Hibernation timeout" such as `3d`, `12h` or `2w`.

### Where the recipe comes from

The recipe that starts and refreshes a preview lives in `.yak/preview.yml` on the repository's default branch. That file is the source of truth. The "Branch deployments" section of the repository settings is a form that applies only while the repository has no `.yak/preview.yml`. Once the file exists, the form shows it read-only. See [Repository config](repo-config.md#previewyml) for the keys.

Every branch uses the default branch's recipe, so a fix to it reaches all branches once it merges. One exception: a pull request that changes `.yak/preview.yml` itself previews with its own copy, so a change to the recipe proves itself before it merges. If that copy is missing, invalid or unreadable, the default branch's recipe is used.

### Idle hibernation and the running limit

Yak runs at most 6 deployments at once (`YAK_DEPLOYMENTS_RUNNING_CAP`). Hibernated deployments only use disk. When someone opens a hibernated preview:

1. If a slot is free, it starts.
2. If Yak is at the limit, it stops the deployment that was used least recently, provided that one has been idle for at least 5 minutes (`YAK_DEPLOYMENTS_EVICTION_GRACE_MINUTES`).
3. If every running deployment was used in the last 5 minutes, the request gets a "server at capacity" response.

### Activity log

Each deployment's page has a timestamped activity log. Every command Yak runs in the container (fetch, checkout, refresh, cold start) and every state change gets an entry with its output and exit code. When a push fails to refresh, start there.

### Troubleshooting

**"Preview unavailable" appears.** The deployment failed to boot. Open its page in Deployments to see the failure reason and the phase that stalled (`cold_start`, `checkout_refresh` or `health_probe`). Common causes: a broken `cold_start` command, migrations that fail on the branch, or a health probe path that returns 404 on the new code.

**The template is stale after a dependency update.** Use "Rebuild from latest template" on the deployment page, or "Rebuild all previews" in the repository's **Previews** section. A rebuild resets the container's database and files.

## Running copies for a review

A running copy is a sandbox with the code of a pull request for one reviewer. It opens at a case that shows the change, with made-up data that Yak prepared. The [review page](dashboard.md#review-a-pull-request) opens on it, under **App**, or on **Files** when Yak cannot run the app. On a phone the page opens on **About**.

Running copies need the hostname of your previews (`YAK_DEPLOYMENTS_HOSTNAME_SUFFIX`, which the playbook sets). Without it, Yak starts nothing, picks no cases, and the **App** tab says that it cannot run the app. Turn on the Ansible variable `yak_thread_app_notes`, which is off by default, and run the playbook. It puts the script in the app that takes the steps of a case and lets a reviewer ask about a place. Without it, a case opens at its page, but Yak cannot take its steps there.

- **One copy per person.** Two people who review the same pull request never see each other's data. The address of a copy opens only for its own person.
- **The same start as a branch deployment.** A copy uses the repository's template and `.yak/preview.yml`, and gets no more access than a branch deployment. Yak is told to keep mail inside the sandbox, and shows a mail as a case of its own. There is no separate mailbox page.
- **Built once.** Yak builds each commit once and saves the result. Every copy of that commit starts from it: yours, a teammate's, and a copy that starts over for clean data. See [Saved builds](#saved-builds).
- **Before and after.** "Before" is a second copy with the code of the base branch and the same data. It starts at the first click.
- **New commits change nothing by themselves.** The page offers "Update my copy".
- **Life.** A copy starts when the review opens, sleeps after 15 minutes without use, and is removed after 24 hours without use or when the pull request closes. When every place is taken, a copy that nobody used for 3 minutes goes to sleep. When all are in use, the new one waits and starts by itself.

Yak runs only pull requests from the repository itself, by people who can write to it. It never runs the code of a fork.

### Saved builds

A saved build is a stopped sandbox in which `cold_start` and `checkout_refresh` ran and the app answered. A copy is a clone of it, so only `cold_start` and the health probe run again. A repository with no `checkout_refresh` and no `.yak/preview.sh` builds nothing, so its copies start from the sandbox template.

- **Pull requests.** Yak builds a pull request when it opens or becomes ready for review, and again 5 minutes after the last push. Drafts wait until somebody opens the review. This happens for a repository that had a review in Yak in the last 7 days. Without a saved build, the first copy waits for one, and everybody who opens the review meanwhile joins the same build and sees its output.
- **The default branch.** Every night Yak builds the default branch of the same repositories. The build of a pull request starts from the newest nightly build that the branch contains, so Docker images and packages are recent. A branch that is older than all of them starts from the sandbox template, because the database of a newer build would be ahead of its code.
- **Cases and videos.** They use the saved build too, when their sandbox is on the main server. On another sandbox server they build for themselves. The "before" of a case starts from the same nightly build as its "after", so both have the same data. A base branch that does not contain that nightly build starts from the sandbox template.
- **Datasets.** A saved build keeps no [dataset](datasets.md). Each copy gets a new one and runs `checkout_refresh` again, so the migrations of the branch run on it. Cases and videos run it again too. Images and packages are in the build already.
- **Life.** A newer commit replaces a build, 7 nightly builds stay, and a build goes after 14 days, with its pull request, or after a new setup. When the sandbox disk is more than 75% full, which is 5 points below `YAK_THREADS_POOL_WATERMARK_PERCENT`, the oldest builds go one by one until there is room, and Yak builds only what a reviewer waits for. Above the watermark itself, where the sandboxes of threads go too, all builds go at once. A change to `cold_start` or `checkout_refresh` makes a new build.
- **Failures.** A build that fails keeps its stopped sandbox, and each copy that waited for it gets a clone, so its terminal still opens.

### A terminal in your copy

The **Terminal** tab opens shells in your own copy, in the project folder. Up to 4 shells can be open at once.

- **Only you.** Nobody else can open a shell in your copy, not even an admin. A shell ends within a minute when you lose the repository on GitHub, when the copy is removed or when the pull request closes.
- **What you can do.** You are a user of your own in the sandbox and may use Docker, so `docker compose exec` works. The memory and processor limits of the copy stay the same.
- **What is not there.** Your GitHub token and your Claude account never go in. Yak also takes out what it needed to build the copy: its GitHub token, the MCP settings, the login of your Docker registry and the variables of `agent_extra_env`. A private image that is not in the sandbox yet can therefore not be pulled after a shell opened. When `agent_extra_env` is set, the first shell restarts the copy once, because a running app keeps its variables.
- **When it opens.** After the checkout and the install, before the app is ready, and also when the app did not start.
- **Nothing is saved to the pull request.** What you change stays in your copy until you pick a case, update the copy or start it again. The page says so there.
- **Sleep.** An open shell keeps the copy awake. After 30 minutes without typing the shell closes, also when a command still runs. The page says so 5 minutes before, and **Keep it open** starts the 30 minutes again. After a sleep, a new shell opens.

`yak ssh` does not reach a running copy.

### Cases

Yak picks up to 5 cases when it has checked the pull request, and again after new commits. A case is a page, an API request, a command, an email or a test run, with the commands that make its data. Yak runs every case twice in a row and shows only the ones that were right both times. Before each case, the data goes back to how it was when the copy started, so a case also works after you changed things by hand. If you used the app before Yak had any case ready, the copy starts over once, at the first case you pick.

A reviewer can describe a case in words. Only that person sees it.

A repository without `.yak/preview.yml`, or an app that has no web page, gets cases that need no page, such as its build and its tests.

## Several apps

A repository that runs more than one app, such as a `web` front end and an `api`, lists them under `apps` in `.yak/preview.yml`. See [Repository config](repo-config.md#previewyml) for the keys. Without `apps`, nothing changes: the preview serves one app on its base address.

Each app gets its own hostname. The default app keeps the base address. Every other app adds `--<app>` after it:

| | Thread preview | Branch deployment |
|---|---|---|
| Default app | `t-<random>.<host>` | `<repo>-<branch>.<host>` |
| Another app | `t-<random>--<app>.<host>` | `<repo>-<branch>--<app>.<host>` |

The default app is the one marked `default: true`. When no app is marked, it is the first one in the list. The default app answers only on the base address: a `--<name>` address for it, or for a repository without `apps`, is an unknown address.

An app receives its own hostname in the `Host` header, so it can route on it. Or give each app its own `port` and let the dev servers listen on different ports.

### Waking and health

Opening any app wakes the whole preview. `cold_start` runs once, not once per app. The health probe checks the default app, on its own `port` when it sets one.

### The Preview panel

When a thread preview has two or more apps, an app switcher appears next to the target picker. Each app remembers the path you opened in it while the panel is open. A new app opens at its `path`, or `/`. An app without an address is a greyed-out entry with a tooltip. On a narrow panel the width switch is hidden.

Notes you leave on the running app belong to the app you made them on.

### Sign-in and sharing

Sign-in is per address. It happens on its own the first time you open an app, so the first visit to each app takes one extra redirect. Share links on the deployment page are per app.

If you add an app after a deployment was created, and the deployment's address has no room for it, the app shows "Rebuild this preview to reach this app". Rebuilding the deployment gives it a fresh address that fits every app, so the old address stops working. Yak sizes that address from the branch's own `.yak/preview.yml` when the pull request changes it, and from the default branch's otherwise.

## Requests

The **Requests** switch in the Preview panel opens a request client for the thread's app. Yak lists the requests it sent while it worked, and you can change one, send it, and compare the answer with an earlier one.

![The Requests view with a list of requests, the request and its response](screenshot-thread-api-requests.png)

- **Reading is free.** Opening Requests does not wake the sandbox. Sending does.
- **Send.** Press Enter in a field, or Cmd or Ctrl+Enter anywhere in the client. A changed copy of a request made by Yak or another person becomes your own request, marked "Changed from". An unchanged send adds a response to the same request.
- **Keys.** A repository names up to 5 test keys under `api` in `.yak/preview.yml`. Yak makes each key in the thread's sandbox the first time a request needs it. Choose a key or **No key** under **Headers and key**. See [Repository config](repo-config.md#api).
- **Endpoints.** With an OpenAPI file, a new request suggests endpoints, changed ones first, and fills in parameters and example bodies.
- **Compare** puts a response next to the one before it, or next to the original of a changed copy.
- **Add note** leaves a note on a response for Yak to read.
- **Copy as curl** uses `http://localhost:<port>` and `$API_KEY`. Run it in the thread's Terminal.

### Requests that Claude sends

When the repository's `.yak/preview.yml` has an `api` block, Claude can send requests to the app itself. Before its first edit of an API change it sends the requests that cover it, for example "Lists orders" for `GET /v1/orders`. After its last edit of a turn it restarts the app if the app does not reload, then sends the same names again, together with the requests that prove the change: the new behavior, the unchanged case and one refusal, such as "Rejects a bad order id". Each request is named by the behavior it shows.

- **The card.** The conversation shows one card per turn with a line for each kept request: its status against the status Claude expected, and what changed since the earlier response. A click opens the request in Requests.
- **Exploring.** Claude can send a request with `keep: false`. It gets the answer and nothing is added to the list.
- **Limits.** Claude waits up to 100 seconds for an answer and keeps at most 5 requests per turn. Claude reads the status, the headers and the first 32 KB of the body. Yak adds the test key when it sends, and the answer Claude reads has the key's exact value replaced. The key is made in the thread's sandbox, where Claude works, so the app or Claude can still reach it there.
- **Pull requests.** Claude does not put response bodies or headers in a pull request, because they can hold keys and personal data.
- **Your note.** **Add note** on a response sends Claude the request and that response with your words, in the next turn.

Limits: 5 minutes for a request from a person, 1 MB for a request body and for the part of a response that is shown, 200 requests in a thread and 10 responses on each request. At most 3 requests go out at a time.

### Waiting and failures

| What happens | What you see | What you can do |
|---|---|---|
| The sandbox is asleep | "Waking your preview. Your request is sent when the app answers." with the wake steps | **Cancel request** |
| The request is queued behind others | "Waiting for the requests sent before it." | **Cancel request** |
| The request is going out | "Sending" and the seconds so far | **Cancel** |
| The app answers 500 or higher | The response, as for any status | **Ask Yak why** |
| No answer in 5 minutes | "No answer after 5 minutes." For a request that changes data it adds "The app may still have done the work." | **Send again** and **Ask Yak why**, with **Ask Yak why** first for a request that changes data |
| The API answers 403 | The response, and the name of the key that was used | none, because the key often works and lacks permission |
| A key could not be made | "The test key could not be made." and the last line of the command's output | **Ask Yak to fix it** |
| The sandbox was removed | "Restoring starts with fresh data, so old ids may not work." | **Restore preview** |
| The thread is closed | "This thread is closed. You can read the responses, but not send." | **Start a new thread** |

**Ask Yak why** puts a message in the composer with the request, the status and the time. It sends nothing until you do. Earlier responses can be read in every state.

A request is sent at most once. Yak never retries, and **Send again** is always your choice.

On a phone, the list of requests is a menu at the top, then the request, then the response.

## Preview repair

When a branch deployment fails, Yak looks into the cause instead of leaving you with a "Preview unavailable" page. This works for repositories with branch deployments on. It is controlled by "Investigate failed previews" in the repository settings, which is on by default.

1. A failed preview starts an investigation. Previews that fail for the same cause share one investigation, and a preview already investigated at the same commit is not investigated again.
2. Claude works out the cause. If the shared recipe on the default branch is at fault, it opens a pull request that fixes it. If the cause is in the branch, no pull request is opened.
3. Yak tells the pull request author on Slack (or the repository's default responsible person, when the author is unknown). A person with several failed previews gets one message. People who turned off Slack direct messages are skipped. A summary also goes to the Yak feed channel.
4. When the repair pull request merges, Yak rebuilds the previews that are still failing and tells the author.
5. While the repair pull request stays open and more previews fail from the same cause, Yak sends a reminder after 3 days.

Yak starts at most 3 investigations per repository per day. After that it posts once that investigations are paused and picks up new failures the next day. The preview of a repair branch that fails does not start another investigation.

## Sharing a preview

Who can open a preview depends on the kind.

Both kinds sit on their own host, and the dashboard session does not reach it. Instead, when you open a preview signed in to Yak, Yak gives your browser a single-use ticket for that one host, valid for 60 seconds. The preview host swaps it for a cookie that works for that host only and lasts 8 hours. After that you can click around without signing in again. When the cookie expires, you are sent back through sign-in and returned to the preview. Nobody else can reuse the ticket or the cookie.

- A thread preview opens for anyone who can see the thread. For a private thread that is the owner and the people it is shared with. The thread must be open and must run on Yak, not on a computer. See [Threads](threads.md) for visibility.
- Pull requests from forks never get a branch deployment.
- A branch deployment opens for any signed-in Yak user. When the deployment belongs to a thread, the thread's visibility applies.

### Share links for branch deployments

To show a branch deployment to someone who is not a Yak user, create a public share link.

1. Open the deployment in Deployments.
2. In "Public share link", set "Expires in (days)" (default 7, maximum 30) and select "Generate share link".
3. Copy the link. It is shown once.

Anyone with the link can open the preview without signing in, until it expires. The first visit sets a cookie, so navigation inside the app keeps working. Treat the link as a secret. Select "Revoke" to invalidate it early.

Share links do not open a deployment that belongs to a private thread. Thread previews have no share link.
