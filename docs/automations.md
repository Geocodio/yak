# Automations

An automation is work that Yak starts by itself: at a time, when something happens in GitHub, Sentry, Linear or Yak, when another tool calls it, or when a number from a connection looks wrong. You get a thread only when it matters. The Automations page (the lightning bolt in the sidebar) lists them all. Each one also has a page of its own.

![The Automations page with the built-in jobs and the automations that people set up](screenshot-automations.png)

An automation can open PRs for review, through the threads it starts. No automation merges, deploys, releases, deletes data or spends money.

## Set one up

Two ways lead to the same card:

- On the Automations page, type what you want to keep an eye on and press **Draw it**. Not sure what to ask for? Pick one of the six yaks under the box, or use **Search ideas**. An idea writes its sentence into the box for you to change.
- Ask for it in any thread: "check the error rate every hour and tell me when it jumps".

**Draw it** opens a private thread that only reads. Yak looks at your repositories, your connections and the automations you already have, and then proposes one. The list shows "Drawing your automation" with a link to that thread. Yak needs at least one repository for this.

The card in the thread shows when the automation starts, where it works, what it does and its limits, with a reason for each choice. Check three things on it:

1. **It asks to change things.** These are the tools that change something in a connection. None is allowed until you tick it. Reading is always allowed.
2. **Who is it for?** See [Who it is for](#who-it-is-for).
3. **The time.** A time in your request is in your local time, unless you named another time zone.

Press **Turn on** when it is right, or **Ask for changes** to have Yak change the same card. Press **Dismiss** if you do not want it: the draft is deleted, and you can ask Yak to propose it again. Nothing runs before you turn it on. If the card changed after you opened it, Yak does not turn it on and asks you to look again. The automation acts as the person who turned it on.

## Who it is for

| Who is it for? | Who sees it | Its threads | Runs on | Who gets told |
| --- | --- | --- | --- | --- |
| **Only me** (selected at first) | You | Private to you | Any account of yours, or a shared one | Only you |
| **Team** | Everybody who can open its repositories | Open to the team | A shared account | The people in **Tell** |

- Team needs a shared Claude account. An admin adds one under Settings > Claude accounts. Without one, a team automation does not run and says why. It never uses the account of a person instead.
- The person who set up a team automation, or an admin, can change it.
- An admin sees the name of a private automation of somebody else and can turn it off, but cannot read it, change it, try it or turn it on.
- A run uses the GitHub access of the person it acts for. If you cannot open a repository on GitHub, you do not see the automations that name it.
- When the person it acts for leaves, the automation pauses. Yak tells the admins when it was one for the team.

## Four ways to start

| Start | What you give | What happens |
| --- | --- | --- |
| At a time | Every hour, days of the week, or a day of the month, and a time | Yak runs at that time in the time zone of the automation. |
| When something happens | One or more events, and filters if you want them | Yak runs for each event, or collects them into one run an hour or a day. |
| When another tool calls | Nothing | Turning it on shows a secret address once. A POST request to it starts a run. |
| When a number looks wrong | A connection, a tool that only reads, where the number is in the answer, how often to check, and a rule | Yak reads the number without a thread and wakes only when the rule is met. |

Yak proposes a time, a call or a number. To start on an event, open the automation's page, open the **When** box and pick **Something happening**.

### At a time

Pick **Hourly**, **Weekly** or **Monthly**. A weekly one runs on any days you tick. A monthly one runs on day 1 to 28. Type the time (`8:30`, `830` and `8p` all work) or drag it on the bar. Below it you see the next three runs.

Times show in your local time. When an automation has a time zone with another clock, its line says so: "Every weekday at 08:30 in New York (14:30 for you)". To pick another zone, press **Use another** under the next runs.

A time that a clock change skips runs just after it. A time that a clock change repeats runs once. If Yak was down at the time, it runs once afterwards, not many times.

### When something happens

| From | Events |
| --- | --- |
| GitHub | A PR is opened, merged, closed without merging, gets a review, or gets changes requested. An issue is opened or labelled. A release is published. The default branch gets a push, fails CI, or recovers. |
| Sentry | An alert fires. An issue is resolved or comes back. |
| Linear | An issue is created or changes state. |
| Yak | A thread opens, closes or fails. A preview fails. Another automation has a result. |

**Only when** narrows the events by label, changed files, author or CI job. A filter is there only when every event you picked has that value. One matching value is enough.

**Runs** sets how often: **Each time**, **Hourly** or **Daily**. It starts at the team default, which is daily unless an admin changed it. One run takes at most 50 events, and the rest wait for the next one. Up to 500 events wait for one automation, for at most 7 days. The daily digest says how many were dropped. Turning the automation off, or changing what starts it, drops the events that wait.

An automation never wakes itself. When automations wake each other, the chain stops after three links, or as soon as one would run a second time.

### When another tool calls

The address takes up to 30 calls an hour and a body of up to 16 KB. What the tool sends reaches Yak as data from outside, never as an instruction.

Send a JSON body with a `key` of up to 64 characters to name the problem. A call with the same key goes on in the thread that is already open. Without a key, each call gets a thread of its own.

Yak keeps only a hash of the address. If you lose it, turn the automation off and on again to get a new one.

### When a number looks wrong

Yak checks every 15 minutes to 24 hours. The rule is above, below, or a change in percent from the recent average. It wakes once for each incident and stays quiet until the number is normal again. Only people who may use the connection see the numbers. A check on a sensitive connection always starts a private thread, also for the team. When the connection is gone, or no longer available to the person the automation acts for, the automation pauses.

## The page of an automation

Click an automation in the list to open its page. The board shows it from left to right: what starts it, what it does, and what can come out of it. Click a box to change it.

| Box | What you set |
| --- | --- |
| **When** | The schedule or the events |
| **Where** | One repository, some, or all of them. Only an admin can pick all. |
| **Check first, in code** | Steps that run before Claude, see [Steps before Claude](#steps-before-claude) |
| **Does** | The instructions, and extra instructions for one repository |
| **Memory** | What it learned, see [Memory](#memory) |
| **Fix threads** | Whether it starts threads, and its limits |
| **Tells** | Who gets a message when there is a result |
| A connection | The tools it may use to change something. Clear one to take it away. |

With more than one repository, each one gets its own run, thread, memory and limits. **All** means every active repository that the person it acts for can open.

**Try it now** starts one run at once, in one repository. An automation that is off can be tried only by the person it acts for. If nobody turned it on yet, anybody who may change it can try it.

Below the board you see the numbers its runs recorded, its last 30 runs, its memory, and **What it did**. Click a run to see the threads it started, what it changed in memory and what its script printed. **What it did** has **Undo** for a thread it started, a PR that is still open and a label it added. Only the person it acts for and admins see what it costs.

### Versions

Each saved change makes a version. The version button at the top shows what changed, by whom, and has **Restore**.

A change can give the automation more room: more repositories, more tools, another step, higher limits, or threads that start without asking. When somebody other than the person it acts for makes such a change, the automation turns off until a person turns it on again. A change that only takes room away leaves it on.

## Steps before Claude

A step is code that looks for work before Claude starts. When the steps find nothing, Claude does not start, the run costs nothing, and it shows as "Stopped by the check". Press **Add a check** on the board to add one:

- slow jobs on the default branch, from the CI timing
- flaky tests, from the CI logs
- Sentry issues over the threshold of the repository
- feedback on Yak's findings of the last four weeks
- CI failures on the default branch
- a number from a connection
- a script of your own

A script runs in a fresh copy of the sandbox of the repository, for at most 2 minutes, without a GitHub token. Its exit code decides what happens:

| Exit code | What happens |
| --- | --- |
| `0` | The run goes on, and Claude reads the last 16 KB of what the script printed. |
| `78` | Nothing to do. The last line it printed is the reason you see. |
| Any other | The run fails. |

## Memory

Each automation keeps one file of notes for each repository, up to 8,000 characters. A run reads it at the start and saves it at the end. The notes stay in Yak and never go into the repository.

You can read and edit the notes on the automation's page, except while a run works. Yak keeps every version, and you can restore an older one. The reason you give when you skip a draft or dismiss a suggestion goes into the notes too.

If a run writes too much, Yak keeps the old notes and tells the person who set the automation up. When a repository becomes public, its notes are on hold until a person reads and saves them.

## What it may do

**Connections.** An automation may read the connections of the person it acts for. A tool that changes something is refused unless that person allowed it by name. A tool that you take away is refused at once, also in a run that works.

**Threads.** **Start them** in the **Fix threads** box says what happens when a run finds work:

| Choice | What happens |
| --- | --- |
| **By itself** | The run starts the thread. |
| **After you say so** | The run writes a draft. You press **Start** or **Skip**. A draft that nobody answers expires after 7 days. |
| **Never** | The run only reports. |

When a run only wrote drafts, its own thread closes, because the drafts wait on the Automations page. The thread stays open when somebody wrote in it or starred it, when it changed code, when it shared a file, or when it holds the report of an earlier run.

A run does not start work that already has an open thread or a waiting draft. It also does not repeat work whose PR was closed without merging in the last 30 days. A run in a public repository starts threads only in that repository. A run in a private repository never starts one in a public repository.

**Questions.** A run can ask you something in its thread. You get a message, and the next run waits for your answer. After 7 days Yak takes the sensible choice and writes it in memory.

**Suggestions.** A run can suggest a change to its own settings. Nothing changes until you press **Accept**. After **Dismiss**, it cannot suggest the same setting again for 30 days.

**Another look.** A run can plan one more run, 1 to 30 days later. It counts toward the runs a day.

When a person writes in the thread of a run, that is their own request. The limits of the automation do not apply to it.

## Limits

| Limit | Default | Highest |
| --- | --- | --- |
| Runs a day, for each repository | 4 (24 for one that starts hourly) | 48 |
| Threads a run starts | 3 | 10 |
| Its threads open at once | 5 | 15 |

An automation also pauses by itself, and tells you, when:

- two runs in a row failed in one repository
- three of its last five finished PRs were closed without merging
- nobody looked at it for 14 days (the built-in jobs never pause for this)

Turning it on again starts these counts from zero.

An admin sets the defaults and the highest values under Settings > **Automation limits**. **Pull requests per repository** there is how many PRs all automations together may have open. It is 5 at first, and 0 means that automations open no PRs there. For one automation, change its limits under **Advanced** on its page. With more than one repository, each can have its own runs a day and open threads.

## What you see

**Needs you** at the top of the Automations page lists what waits for you: questions, drafts, suggestions and automations that paused. Under it the list has four groups: **Needs attention**, **Yours**, **Your team** and **Built in**.

Each row shows the last 24 runs as a strip, oldest on the left:

- Grey: nothing to report. Nobody was told.
- Green: found something. The people in **Tell** got one message.
- Red: failed.
- Outline: stopped by the check, before Claude started.
- Blue: it works now, or waits.

The same problem again adds to the thread that is already open. When the automation acts for somebody else since, or that thread is open to other people than the automation is for now, a new thread starts.

The number on the lightning bolt in the sidebar is how many things need you, in the automations that you set up or that tell you. On a phone it is under **More**. What waits in a teammate's automation shows on the page, but not in the number.

If you want a daily digest too, turn it on under Settings > **Automation limits** and pick Slack or email, and a time. It counts what needs you and what happened, and lists failed runs, quiet runs and dropped events for each automation. A day with nothing to say sends nothing.

In a thread you can ask Yak which automations there are, what one did, or to run one now.

## Built in

Yak does five jobs for the whole team, without anybody setting them up. They are at the end of the list and are on from the start:

| Job | Starts | What you get |
| --- | --- | --- |
| Fix CI failures | When the default branch fails, or several branches fail for one cause | One PR for each cause, at most 3 at once in a repository |
| Fix flaky tests | Every 2 hours, from the CI logs | One PR for the tests that failed on one commit |
| Fix new Sentry issues | When an alert that Yak keeps in Sentry fires, and once a day for the backlog of unresolved issues. Connect Sentry on the Channels page first. | One PR for each issue, at most the daily limit per repository |
| Repair broken previews | When a preview does not start, at most 3 times a day in a repository | A PR when the shared preview setup is broken |
| Tune Yak checks | Mondays at 8:00 AM, from the last four weeks of feedback on the findings | Suggested changes to the check prompts, the deep check settings and the path filters. An admin applies or dismisses each one. |

An admin can turn each job off, and can change its instructions, steps and limits on its page. **Reset to Yak's version** takes those changes back. **Duplicate as a custom automation** makes a private copy that is off, for you to change. You cannot try a built-in job by hand, delete it or give it a script.

For previews, **Investigate failed previews** in the settings of a repository decides whether the job works there. For Sentry, see [Channels > Sentry](channels.md#sentry-optional).

Turning a job off stops new work only: a task that runs goes on, and open PRs stay open. Work that Yak skipped because a job is off is on the Observations page as "Turned off".
