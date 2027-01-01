# Sub-threads

A sub-thread is a smaller thread that a thread hands a piece of work to. The parent and its sub-threads together are a stack. Use sub-threads to split a large job into parts that run side by side, or to send Claude off to research something without losing the main thread's context. A sub-thread is not a [subagent](concepts.md#subagent-or-sub-thread), which works inside one thread on the same branch.

![The Stack panel of a thread with three sub-threads in different states](screenshot-stack-panel.png)

## How sub-threads start

Claude starts a sub-thread with a name, a kind, a brief, and optionally a model. You can also add one yourself (see below). A sub-thread runs on the same Claude account as its parent, and its page shows the brief it was given.

| Kind | What it is for |
|---|---|
| Implement | Code changes on its own branch, in its own sandbox that starts as a copy of the parent's. It can also work in another repository, in which case it opens its own pull request there. |
| Mockup | Like Implement, for visual work. Files it saves to `.yak-artifacts` are listed in its result. |
| Research | Reading and investigating. It runs in the parent's sandbox in a read-only copy of the code, takes no sandbox of its own, and never changes the parent's files. It sees every repository the parent has. |
| General | Any other work, in its own sandbox, without a branch. |

An Implement or Mockup sub-thread works on a branch named `yak/<parent branch>/<name>`.

Claude can send shared files along with a brief, such as a mockup to follow. The sub-thread gets a copy of each with its first message, within the size and number limits of attachments. Claude names each file one by one. When a file cannot come along, the sub-thread is told which one.

## A sub-thread or a separate thread

A sub-thread does a piece of the work of its main thread, and its result comes back there. A **separate thread** is for independent work that has little to do with the thread you are in, such as a bug you notice on the way. It has its own sandbox, branch and pull request, it is not in the stack, and nothing comes back.

Ask for one in your own words: "start a separate thread for the slow CSV export". It starts at once, and a card in the conversation links to it. Yak uses a sub-thread unless your words say that you want a separate thread. When it is in doubt, it asks whether the work is part of this thread. It never starts a separate thread that nobody asked for.

- Yak writes the first message of the new thread for you, and that message says so and links back. It cannot approve anything in your name, so a push or merge still needs your own message there.
- Shared files go along when Yak names them. The card says which file could not come along and why.
- A separate thread that starts from a private thread is private too. You can share it from its own page.
- From a thread with [public repo limits](public-repos.md), a separate thread can start in another repository, also a private one, that you can open on GitHub. Yak can suggest the repository.
- A teammate who may not open the new thread sees only that Yak started one, without its title or a link.
- A sub-thread, an idea and an automation run cannot start one.

## One job with several pull requests

A thread can change several repositories itself (see [Multi-repo threads](multi-repo.md)). When the work is better done side by side, Yak splits it. The thread you wrote in becomes the **main thread**: it plans, answers you and tests the result, and writes no code. Each part gets a sub-thread with its own pull request, also the part in the main thread's own repository.

When the plan is clear, the parts start at once. Ask to see the plan first ("show me the plan before you start") and nothing starts until a person selects **Start all 4**. Each part works for the person who wrote its brief: the one who asked for it, or the one who edited the brief on the board. It uses that person's accounts for [connections](connections.md), and results, failures and questions go to them. Selecting Start changes nothing about that, and neither does another model or another order. Everybody who asked for a part or edited it stays in "Requested by" on the pull request and in the co-owner check.

### The board

The plan is one card in the main thread's conversation, at the place where Yak made it. It stays there and updates while the parts run.

![The board of a job in four repositories: one part is ready, one failed, one asks a question and one waits for its CI](screenshot-plan-board.png)

| On the card | Meaning |
|---|---|
| Header | How many parts are ready, and how long the job has taken. |
| Row | One part: its name, its repository, what it does now, its steps ("3 of 6 steps"), its time and its pull request with the state of CI. "Merge first" marks the pull request that the others wait for. |
| Moving dot | A message that went to a sub-thread or came back from it. There is no dot when your device asks for reduced motion. |
| **Joint test** | Shows only when the plan has a joint test. See [The joint test](#the-joint-test). |
| **Open all 4 in GitHub** | Opens every open pull request in its own tab. The line beside it says which one to merge first. |

Select a row to open it. It shows the brief that was sent, the steps, what came back, the files and the messages between the two threads. Below that are the actions: open the sub-thread or its files, **Stop** while it works, and **Run again** when it is done. **Run again** lets you change the brief first, and the work goes on in the same branch and pull request.

A part that fails never stops the other parts. Its row is open when you come to the thread and offers **Try again**, **Change the brief** and **Leave it out**. The job goes on with the rest.

### Change a plan that waits

Before the start, open a row to read its brief. Then you can edit the brief, pick another model, or leave the part out. To change more, write a message in the main thread. Yak makes a new plan in place of the old one. After the start, Yak can still add parts and replace the ones that have not started. A part that works keeps its brief; Yak sends it a message instead.

### The timeline

**Timeline** on the card shows every part as a lane under one time axis: when it waited, worked, ran its CI and recorded its walkthrough. Select a bar to open that part. **Show as table** gives the same times as text.

### The joint test

A plan can ask for a joint test when the parts must work together. It starts by itself when every part has a pull request. It runs for the person who asked for the plan. The main thread puts the branches in one sandbox and tries them. When something does not fit, the part that must change goes back to work, and the test runs again after that. A part goes back at most twice. After that Yak tells you which part keeps failing and asks what to do; pressing **Run again** on that part gives it two new tries. The test starts again only when every part that went back has finished and pushed something new. When Yak adds a part to the plan after the test, the test is due again as soon as that part has its pull request.

The test waits until the main thread is free and answers people first. A part that needed no change, or whose pull request a person closed, is left out of the test. A test that ends without a result, or that a person stops, counts as a try: Yak tries twice and then asks. When a part that went back pushes nothing new, Yak asks as well, so the test never waits for something that does not come.

### All of it is ready

Yak tells the people who asked as soon as every pull request of the job is open and its newest commit passed CI, no part works or waits, and the joint test passed. A part that needed no change, or whose pull request a person closed, does not hold the message back: the message names it. A new commit on any part starts the wait again, and the message comes once more when CI passed for it.

### The checklist

When the work is ready, Yak can leave a short list under **Before you merge**: at most three things that only a person can judge. Each item has a box to tick and one button that opens the right place, such as the preview, the files, the pull request or the walkthrough. The button opens the files or the preview of the sub-thread that did the work. The list goes away when nothing is left to merge. It is a help for you and never blocks a merge.

Once a second person has taken part in the thread, the conversation says who started or changed the plan, and the checklist says who ticked an item.

## Add a sub-thread by hand

1. Open the thread and select the Stack panel.
2. Select "Add a sub-thread". The button shows only on a thread you can drive, and only while the thread runs on Yak (not on your computer).
3. Fill in the form.

| Field | Meaning |
|---|---|
| Name | A short name, up to 60 characters. |
| Brief | What it should do, what to leave alone, and what to hand back. |
| Kind | Implement, Research, Mockup or General. Default is Implement. |
| Model | Sonnet, Opus or Haiku. Default is Sonnet. |

4. Select "Start sub-thread". The dialog tells you how many sub-threads are awake and how many of 12 you have used.

A stack can hold up to 12 sub-threads.

## Rules

- A stack has one level. A sub-thread cannot start sub-threads of its own.
- A thread cannot start sub-threads when it is closed, when its stack was stopped, or while it runs on your computer. Bring it back to Yak first (see [Teleport](teleport.md)). You cannot start sub-threads from a local Claude Code session.
- Only Implement sub-threads can work in a different repository. A Research sub-thread sees every repository of its parent.
- A sub-thread and its parent can message each other, and so can siblings in the same stack. A sub-thread is told that its parent is an agent: it can answer from its plan but cannot approve anything for a person.

## The awake limit

Implement, Mockup and General sub-threads each hold a sandbox. By default the stack runs as many of them at once as fit (`YAK_THREADS_CHILD_AWAKE_LIMIT` is 0). A job in four repositories uses every free place. When another person waits for a place, with a thread or a sub-thread, the next free place goes to the person with the fewest awake sandboxes. Set a number to hold a stack to that many at once. More wait in a queue ("Starts when another sub-thread finishes") and start in order as places free up, however long that takes: waiting is never a failure. Research sub-threads do not count.

The Stack panel shows "As many as fit can run at the same time", or the number you set. Use **Change** and the stepper ("Allow fewer at a time", "Allow more at a time") to change it. "As many as fit" comes after the largest number. A number goes from 1 up to every awake place of the servers that the main thread can use (`YAK_THREADS_AWAKE_CAP` on one server). Only while a thread of another person waits for a place does one person's share count (`YAK_THREADS_PERSON_AWAKE_CAP`): then that share is the largest number you can set, and your threads with their sub-threads together get no new place above it. A sub-thread can wait for a place whatever the number says. See [Threads](threads.md) for sandbox capacity. With [sandbox servers](operations.md#sandbox-servers), a sub-thread that starts from a copy of its parent's sandbox runs on the server of its parent.

## How results come back

When a sub-thread finishes, Yak pushes its branch (Implement and Mockup), destroys its sandbox, and queues its result for the parent. Results are delivered to the parent as one message once every sub-thread is done, or after 10 minutes (`YAK_THREADS_CHILD_RESULT_WAIT_MINUTES`), whichever comes first. A failure or a question goes to the parent at once. A sub-thread with its own pull request (every part of a plan, and any sub-thread in another repository) keeps its branch to itself: the parent is told not to merge it.

If a sub-thread fails because its runner crashed or a turn ended in an error, Yak starts it again by itself, twice by default (`YAK_THREADS_FAILURE_RETRIES`), and tells it the error text. After that the person whose request failed is told and decides: the one who wrote to the sub-thread, or else the one who asked for it. The same happens when the CI of its commits stays red after the corrections (`YAK_MAX_ATTEMPTS`): the parent hears the name of the failed CI check and the pull request, once. Account problems, usage limits, runaway guard stops and stops by a person never start again by themselves. The other sub-threads keep going. A sub-thread that runs again finishes like the first time: Yak pushes its branch, waits for CI, opens or updates its pull request and reports to the parent.

The parent's conversation shows what was said between the threads: the brief, messages, questions and answers, each with the sub-thread's name. Text that Yak writes for a thread of the stack never shows as a person's words. While it waits, the queue shows one line: "Results from sub-threads", "Message from website", "Note about a sub-thread", "New try of this sub-thread" or "Test of all parts together". Nobody can edit it, remove it or hold it for a decision, but its place in the queue can change.

## Waiting for a place

A thread that waits for a free sandbox says so from the first second: "2nd in line for a sandbox". Below that it lists the awake sandboxes, the one that frees first on top. Select a row to open its thread (a thread you cannot open shows no title). **Run next** moves it to the front of the line and keeps the next free place for it. It never stops another thread. Anyone who can drive the thread may press it, and a second press changes nothing.

## Controls

| Control | What it does |
|---|---|
| Stop stack | Stops every running turn in the thread and its sub-threads, kills Research sub-threads, drops sub-threads that were waiting for a slot, and blocks new sub-threads. Nothing is deleted. Asks "Stop the whole stack?" first. |
| Take it over | Results and failures of this sub-thread no longer go to the parent, and any result still waiting is dropped. You drive it from now on. The board and the page of the sub-thread name you: "You drive this now" for you, "Jane drives this now" for others. |
| Split it up | Tells the parent that you asked for this sub-thread's work to be split into smaller sub-threads or steps. |
| Drop it | Closes the sub-thread and tells the parent not to wait for its result. |
| Run again | Starts the sub-thread again on the same branch and pull request. Leave the brief empty to keep it, or write a new one. With a new brief the sub-thread works for you from then on. With the old one it goes on for the person it worked for. |

Stop, limit, take over, split, drop, run next and run again are recorded with the person who did them and show in the conversation once the work is shared. "Take it over", "Split it up" and "Drop it" appear on a sub-thread that failed, and "Run again" on one that failed or is done, on the sub-thread's row in the Stack panel and on its row of the board. They need the right to drive the thread.

## Where sub-threads show up

- In the thread list, sub-threads nest under their parent. Expand or collapse them with "Expand sub-threads" and "Collapse sub-threads". They start collapsed when nothing happens in them, for example when all are merged. A parent whose sub-thread waits for you says what it needs, for example "Website asks you: Which form?", or "3 sub-threads need you".
- The parent's conversation shows the board, with one row per sub-thread. See [The board](#the-board).
- The parent's conversation has one line for each message between the parent and a sub-thread. Select a line to read the whole text and to open the sub-thread.
- A question a sub-thread asks at the end of a reply shows on the parent as a card at the end of the conversation, for example "Website asks". Answer it there. See [Questions](threads.md#questions).
- A sub-thread's page shows a banner that it is a sub-thread, a link to its parent, and its brief as one line. Select the line to read the whole brief.
- The Preview panel gets a tab for each Implement or Mockup sub-thread that has a sandbox. See [Previews](previews.md#thread-previews).

## Visibility

A sub-thread uses the visibility of the top thread of its stack, and only that thread's owner can change it. See [Threads](threads.md) for private threads.

When the main thread is private, its sub-threads work and commit as usual, but nothing goes to GitHub before the owner agrees. A card on the main thread asks once for all of them, for example "Publish 3 branches to GitHub?". Select **Publish**. Yak then pushes every branch and opens the pull requests, also for sub-threads that finished long ago or that failed. From then on the family publishes like any other.

Only the owner can give that answer. Until then each sandbox keeps the only copy of its work. Yak stops such a sandbox to free its place, but never removes it. Deleting the thread throws the work away.

A sub-thread of a limited thread is limited too, and text that a private thread writes for a public sub-thread goes there at once, so it can end up in public. See [Public repos](public-repos.md).

## Usage alerts

Yak tells the stack's owner when a stack crosses a usage mark. Each mark alerts once, and nothing is paused.

| Mark | Default | Setting |
|---|---|---|
| Turns | Every 50 turns | `YAK_THREADS_STACK_ALERT_TURNS` |
| Sub-threads started | Every 12 sub-threads | `YAK_THREADS_STACK_ALERT_CHILDREN` |

The owner is notified, and gets a push notification when "High usage" is on. See [Notifications](notifications.md).
