# Automations

An automation is work that Yak starts by itself: at a time, when another tool calls it, or when a number from a connection looks wrong. You get a thread only when it matters. Use the Automations page (the lightning bolt in the sidebar) to set one up, turn it on and off, and see what it did.

![The Automations page with the built-in jobs and the automations that people set up](screenshot-automations.png)

## Set one up

Two ways lead to the same draft:

- Type what Yak should do, and when, in the box at the top of the Automations page and press **Draw it**. Not sure what to ask for? Pick one of the six yaks under the box. Each one stands for a kind of work and shows its ideas, and an idea writes its sentence into the box for you to change.
- Ask for it in any thread ("check the error rate every hour and tell me when it jumps"). Yak proposes it with a card in the thread. Until somebody turns it on, you can ask for changes there and Yak changes the same draft.

A draft shows when it starts, what Yak does, what it may do without asking, and who gets told. Nothing runs yet. If Yak could not read your sentence, the form opens empty with your words in it.

A time in your request is in your local time, unless you name another time zone.

Press **Change** to edit every field, then **Turn on**. The automation then runs as you. Pick the account and model in the "Runs on" strip. When the draft changed after you opened the page, Yak does not turn it on. It shows the new text and asks you to look again.

## Who it is for

Every automation answers one question, in the box where you write it, on its draft and under **Change**:

| Who is it for? | Who sees it | Its threads | Runs on | Who gets told |
| --- | --- | --- | --- | --- |
| **Only me** (selected at first) | You | Private to you | Any account of yours, or a shared one | Only you |
| **Team** | Everybody | Open to the team | A shared account | The people in **Tell** |

- Team needs a shared Claude account. An admin adds one under Settings > Claude accounts. Without one, a team automation does not run and says why. It never uses the account of a person instead.
- The person who set an automation up, or an admin, can change one for the team. Only the person who set it up can take it back to **Only me**.
- A change counts for new threads. Threads that are already open keep who can see them.
- An admin sees the name of a private automation of somebody else, and can turn it off or delete it, but cannot read it, change it, try it or turn it on.

The page lists them in this order: **Team**, **Only me** and **Built in**.

## Three ways to start

| Start | What you give | What happens |
| --- | --- | --- |
| At a time | Every hour, the days of the week, or a day of the month, and a time | Yak runs at the next time in the time zone it was set up in. A time that does not exist on a clock change runs once. A missed time runs once, not many times. |
| When another tool calls | Nothing | Turning it on shows a secret address once. A POST request to it starts a run, up to 30 an hour. A body over 16 KB is refused. What the tool sends reaches Yak as data from outside, never as an instruction. |
| When a number looks wrong | A connection, a tool that only reads, where the number is in the answer, how often to check (15 minutes to 24 hours) and a rule (above, below, or moves by a percent) | Yak checks without a thread. It wakes only when the rule is met, once for each incident, and stays quiet until the number is normal again. Changing the check starts again without earlier numbers. |

A call automation keeps only a hash of its address. If you lose it, turn the automation off and on again to get a new one.

### The schedule

Pick **Hourly**, **Weekly** or **Monthly**. A weekly one runs on any days you tick. Type the time (`8:30`, `830` and `8p` all work) or drag it on the bar. Below it you see the next three runs.

Times show on the clock of your browser, with 12 or 24 hours, and in your local time. When somebody set an automation up in a time zone with another clock, its line says so: "Every weekday at 08:30 in New York (14:30 for you)". To pick another time zone yourself, press **Use another** under the next runs.

An hourly automation that you ask for may run 24 times a day. Others start with a limit of 4.

## What it may do

An automation reads the connections you may use. A tool that changes something in a connection is refused unless you allowed it by name, when you turned the automation on or later under **Change**. A tool that is allowed later counts from the next run; one that is taken away is refused at once. Everything else in the row's "Without asking you, it may" list is what Yak will do on its own. After the run has ended, anybody who writes in its thread can ask for more, and Yak does it as their own request, also while a new run waits behind it.

## What you see

Each row shows the last 24 runs as a strip, oldest on the left:

- Grey: nothing to report. The run did not make a thread and told nobody.
- Rust: found something. A thread opened and the people in **Tell** got one message.
- Red: failed. Two failed runs in a row pause the automation and tell you.
- Outline: did not run.

The same problem again adds to the thread that is already open, instead of starting a new one. When the automation acts for somebody else since, or that thread is open to other people than the automation is for now, it starts a new one. **All runs** lists the newest 100. **Try it now** starts one run at once, and only of the version that the page shows; it links to its thread, or says why it did not start, for example because the last run is still working. Trying a draft that a thread proposed runs it for you and leaves the draft to everybody in the thread. When somebody else changed an automation that is off, only the person it acts for can run it, after turning it on again.

At most 1 to 48 runs start in 24 hours. The numbers of a check show only to people who may use the connection they came from. A check on a sensitive connection always starts a private thread, also for the team.

## Built in

Yak does four jobs for the whole team, without anybody setting them up. They are at the end of the list and are on from the start:

| Job | Starts | What you get |
| --- | --- | --- |
| Fix CI failures | When the default branch fails, or several branches fail for one cause | One PR for each cause |
| Fix flaky tests | Every 2 hours, from the CI logs | One PR for the tests that failed on one commit |
| Fix new Sentry issues | When an alert that Yak keeps in Sentry fires, and once a day for the backlog of unresolved issues. Connect Sentry on the Channels page first. | One PR for each issue, at most the daily limit per repository |
| Repair broken previews | When a preview does not start | A PR when the shared preview setup is broken |

An admin can turn each job off, and can pick the repositories it works in under **Works in**. A repository that you add later is included. For previews this is the same setting as **Investigate failed previews** in the settings of a repository.

The Sentry job has a policy that an admin sets on its card: minimum level, event count and window, daily limit, and whether the backlog is included. Each repository can override it in its settings. Saving the policy or the switch queues a sync that updates the alerts in Sentry, and turning the job off deletes them. The card shows how many alerts are in sync and whether any failed. See [Channels > Sentry](channels.md#sentry-optional).

Turning a job off stops new work only: a task that runs goes on, and open PRs stay open. Work that Yak skipped because a job is off is on the Observations page as "Turned off".

In the strip of a built-in job, rust is a task that opened a PR, grey is one that ended without a PR, and red is one that failed. What these jobs do is part of Yak, so you cannot change their text or try them by hand.
