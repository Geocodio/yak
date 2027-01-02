# Threads

A thread is where you work with Claude on a change or a piece of research. Start one from the dashboard, watch Claude work, send messages, review the changes and open pull requests. For the ideas behind threads, turns and tasks, read [Concepts](concepts.md) first.

![The thread page: conversation on the left, the Environment panel on the right](screenshot-thread-page.png)

## Start a thread

Select **New** at the top of the thread list, or press `Cmd+Shift+O` (`Ctrl+Shift+O` outside a Mac). A dialog opens over the page you are on. Fill in the form and select **Start change** (or **Start research**). `Cmd+Enter` also starts it. The same form is also a page at `/threads/new`. On a new install with nothing set up, the home page (see [Dashboard pages](dashboard.md#home)) shows the form below a short checklist.

![The new thread form with the mode switch, the Runs on strip and the repository picker](screenshot-new-thread.png)

| Field | What it does |
| --- | --- |
| Description ("What should Yak do?") | Say what is wrong or what you want, and where to look if you know. Paste or drop screenshots and files to attach them. Type `@` to pick a repository. |
| Mode: **Change** | Yak makes the change and opens a pull request for you to review. With several changing repositories you get one pull request per repository. |
| Mode: **Research** | Yak investigates and answers or writes a report, or carries out an action in a connected tool (see [Actions](channels.md#actions)). No pull request. Every extra repository becomes read-only context. |
| Mode: **Idea** | Yak shows you an idea as a page you can try. No repository and no pull request. It starts as **Only me**, whatever your default is. See [Ideas](#ideas). |
| Primary repository | The repository the thread starts from. Pick it from the chip below the form. |
| **New branch** | The branch the thread works on. Pick an open pull request or branch here to continue it. See [Continue a pull request or branch](#continue-a-pull-request-or-branch). |
| **No repository** | The first choice in the repository chip. Use it when the work does not start in a repository, such as a report, a page or a question. Yak works in an empty workspace and shares the files it makes. When the work needs a repository, Yak adds it with its own branch and pull request. See [Threads without a repository](#threads-without-a-repository). |
| **Add repo** | Adds up to 6 repositories in total. Each extra repository is **Changes** (Yak edits it and opens a pull request) or **Context** (Yak reads it, and anything it writes there is thrown away). Yak checks that it can reach the repository before the chip appears. See [Multi-repo threads](multi-repo.md). |
| Runs on (Claude account) | The Claude account the thread runs on for its whole life. The default is your default account. If you have no account yet, the form shows the shared account and a link to add your own. If no account works at all, you cannot start. See [Claude accounts](claude-accounts.md). |
| Model | The Claude model for the first turn. You can change it for any later message in the composer. |

The thread opens as soon as you start it. The first start takes longer with extra repositories, because Yak clones them and runs their setup. The Environment panel shows how far each one is.

## Continue a pull request or branch

To work on something that is already open on GitHub, select **New branch** next to the primary repository and pick a pull request or branch. You can also paste the link of a pull request into the description. The start screen lists your own open pull requests below the form, if your GitHub account is linked.

- The pull request belongs to the thread from the start. Yak waits for its CI, fixes what fails and answers its reviews.
- The description is optional for a **Change** on a pull request. Without one, Yak fixes failed CI and addresses the open feedback. When there is nothing to fix, Yak changes nothing and tells you where the pull request stands.
- Yak only adds commits to the branch. It never force-pushes to it, renames it or deletes it.
- A branch without a pull request gets one after the first turn.
- **Research** reads the branch, changes nothing and does not answer reviews.
- When the pull request or branch has a thread already, the form says so. **Open thread** takes your text along as a draft; **Start a new one** starts a second thread on the same branch.
- For a teammate's private thread the form names the owner and nothing else. You can request access or start your own.
- Pull requests from forks are listed, but Yak cannot push to a fork.

A `/yak` comment on a pull request is different: it asks for one thing, and the pull request stays with its author. Yak answers by default. It changes the pull request only for its author, for the thread's owner, or when the text clearly asks for a change. A comment from someone who cannot see a private thread goes to a separate guest thread for the pull request.

## Threads without a repository

Choose **None, added when needed** under Repositories to start a thread that has no repository. Yak gives it a sandbox with an empty `/workspace` folder. The header of the thread and the tooltip of its row in the list say "No repository" until a repository joins.

- Yak writes files in the workspace and hands results over as shared files, which stay after the sandbox is gone.
- The workspace has no branch, push, pull request, preview or dataset. Its files never count in the change totals, and they do not keep a thread open.
- When the work needs a repository, Yak adds it. It joins with its own branch and pull request, and a co-owner can be asked first, as for any other pull request.
- Sub-threads can name any repository.

## Ideas

An idea is a thread for something you do not know enough about to ask for as a change. Pick **Idea** in the start form, or write one sentence on the [Ideas page](dashboard.md#ideas). An idea starts without a repository and only you can see it. Switch it to **Team** before you start, or share it later (see [Private threads](#sharing-and-private-threads)). Starting an idea does not change your default visibility or the repositories the form remembers.

- Yak answers your first message with a page: a sample table, a before and after, a prototype you can click, a small calculator. The data is made up, and the page says so.
- An idea has a screen of its own: the talk on the left, one big picture on the right, and **Everything so far** under it. The light bulb in the icon rail leads back to all ideas. The thread list stays open or folded, as you left it. You can [make the talk wider](#the-thread-page).
- The picture is the newest page, and a page that Yak saves later shows there without a click. `where-are-we.html` shows by itself only while there is no other page.
- What you open yourself stays. After you pick another page or an earlier version, a new page is only a line in the talk and an item in the row. Pick the newest page, and new pages show by themselves again. A new page also waits while you write a note or fill in a field on the page.
- Each page Yak makes is one line in the talk, with its version. Click it to see that version. **Before and after** puts a version beside the one before it, and **Point at something** pins a note on the page.
- Under the picture is every page and file, then the app of the idea and those of its builds, when there are any, then what runs now. The app says **Running app** or **Sleeping app**; opening one that sleeps wakes it. When the sandbox of a build was removed, its app says **Removed app** and opens on **Restore preview**. The own app of an idea is not on a branch, so it goes with its sandbox and leaves the row; the shared files stay. A repository that the idea only reads is not its app. A small picture runs no script, so a page that draws itself with a script can look empty there.
- Yak can end a reply with up to three next moves. A click puts the words in the message box, and you send them.
- On a phone the screen has two tabs, **Talk** and **Picture**. A dot on **Picture** says that there is a new page.
- Say what you want to see next, in any order. Yak shows it, runs a small test and gives you the numbers, or reads pages and links them.
- Ask Yak to grill the idea and it asks you one question at a time. **Where we are**, the first page in the row, shows what you decided, what is still open, what Yak looked at and what it tested. **Answer** beside an open question starts a message about it.
- Yak picks the repositories that the idea is about by itself, from those that everyone who asked in the idea can open on GitHub. It draws the first page at once, says what it is looking at, and then changes the page to show the real names, fields and screens.
- An idea never becomes a pull request. Yak only reads the repositories it adds, and it pushes nothing from an idea. A build is always a thread of its own.
- When the idea is ready, use **Linear ticket** or **Build it** at the top. They show once the idea has a page. Both start from the same text, the shared file `build.md`: the goal, what was decided and tested, what is still open, which repositories it needs and how to check the result. While there is no text, **Write the text** asks Yak for it. An idea that needs more than one build has a text for each, `build-<name>.md`, and both buttons list them.
- **Linear ticket** shows the text first. **Create ticket** then has Yak make the ticket from exactly that text. When no ticket comes back, **Try again** first looks for one that the last try made. Where Yak cannot create tickets, you can copy the text.
- **Build it** opens the **New thread** form with the text and the repository it names. Nothing starts until you start it, and the build of a private idea is private unless you change that. A thread starts with at most 10,000 characters, so the form asks you to shorten a longer text. The shared files that the text names, such as a page to follow, come along as attachments, and the form names each file that cannot. The new thread sees nothing else of the idea, and it works like any other thread.
- Once a build started, the idea shows **1 build** at the top (on a phone in its menu). It lists every build with its state and a link to its thread, also the ones that Yak started when you asked in the talk. **Build it** then offers only the texts that have no build. When all of them have one, **Build again** in the list starts another. A build that closed without a merge stays in the list, and its text can be built again. The list also says when a text changed after its build started.
- You can also ask in the talk: "build this". Yak then starts a [sub-thread](sub-threads.md) for each build, in the repository it belongs to. It does that only when a person in the idea asks for it. Each sub-thread opens its own pull request, and people review and merge it.

### Let an idea rest

Choose **Let it rest** at the top of the idea (on a phone in its menu) or on the card of the Ideas page: next week, next month, a day you pick, or until you open it. A resting idea leaves the thread list. A search still finds it, and it shows under **Needs you** when Yak asks you something in it.

When the day comes, in the time zone you were in when you picked it, the idea is at the top of the Ideas page and the light bulb in the icon rail gets a dot. Yak sends no push, email or Slack message. **Open it** ends the rest, and **Not now** lets you pick another day. A message, an answer or a comment also ends it. The rest belongs to the idea: everybody who can write in the thread can change it.

## The thread list

The sidebar lists open threads (hide it with the `[` key, or with the panel button that shows when you point at the top of the list, and bring it back with **Show threads** on the icon rail). Until you choose other groups, a group says who does the next step, and what needs you comes first:

| Group | What is in it |
| --- | --- |
| **Needs you** | A question, a held step, a decision or a failure that waits for your answer |
| **Your turn** | A pull request to review or to merge, failed CI, or finished work that waits for what you want next |
| **In progress** | Yak works, or CI runs |
| **On your computer** | Threads you teleported, until you teleport them back |
| **Waiting on others** | A review or an answer by somebody else |
| **Your PRs without a thread** | Your own open pull requests on GitHub that no thread has |
| **Done today** | Threads whose pull requests are merged. The group is called **Done** when one of them is older than a day |
| **Collecting dust** | Threads that are quiet for longer than your "collecting dust" setting |
| **Snoozed** | Threads you snoozed, until the day you picked |
| **Without an owner** | See [Threads without an owner](#threads-without-an-owner) |

The groups below the line ask nothing of you. **Done today**, **Snoozed** and **Without an owner** are folded until you open them; a folded group still shows the thread you have open. When nothing waits for you, the list says so at the top.

A thread stays out of **Your turn** while Yak still fixes or checks its own findings. When Yak stops and leaves findings open, a thread you approved is in **Your turn** until they are fixed or dismissed. A thread you approved is in **Waiting on others** while a teammate you asked still has to review, also when GitHub would let you merge. A main thread stays out of **Your turn** while a sub-thread works, starts or waits for a free place, unless something else needs you, for example failed CI, a decision or work to publish. A thread on your computer stays in **On your computer**, also when its pull request waits for your review or its CI fails. Only something that asks you for an answer, such as a question or an access request, moves it to **Needs you**. A thread that stays open after its pull requests merged goes to **Done today** too, unless something is left: work that is still to do, a request that failed, a reply you did not read yet, a change without a pull request, or a sub-thread that works, asks something, failed or is on a computer. An idle sub-thread does not count, whoever asked for it.

**Your projects** stands above the groups. See [Projects](projects.md#find-a-project).

In each group the thread that started last comes first. New activity does not move a thread within its group, but a thread changes group when its state changes or, grouped by last activity, when it becomes active on a later day. **Starred** threads sit on top, sorted by state first and then by start, so a starred thread moves within that group when its state changes. The search icon button beside **New** opens the command palette, which finds threads by title, repository or branch, closed ones included (see [Command palette](dashboard.md#command-palette-and-keyboard-shortcuts)). Sub-threads sit under their parent (see [Sub-threads](sub-threads.md)). Closed threads leave the list. While you can see no thread at all, the list says "Your threads come here." and has no menu. Filters without a result say "No threads match these filters".

The title of the list, such as **Mine**, is its menu. Pick a view at the top:

| View | Shows |
| --- | --- |
| **Mine** | Threads you started, own or took part in, plus the threads without an owner that wait for a person |
| **Everyone** | Every open thread you are allowed to see |
| **Closed** | Closed threads |

Below the views, the menu changes what the list shows:

- **Filter**: state, pull request, repository, source, who started the thread, last activity, unread and no owner. Pick as many values as you like. The filters that are on stand in a line under the title; click them to remove them all.
- **Group**: by state, last activity, repository, project, source or who started the thread, and then by a second one of these inside each group.
- **Sort**: newest first, latest activity or A to Z, inside each group.
- **Row details**: what a row shows besides its title. At first that is what happens now, the pull request, and who started the thread when it was not you. See [The thread list](dashboard.md#the-thread-list) for how to read a row.

Your groups, order and row details follow your account to every device. The filters stay on the device you are on.

**Save as new view…** keeps the filters, groups, order and row details under a name, for you or for the team. When you change something while a saved view shows, the title says **edited** and the menu offers to update the view. The entry with the view's name lets you rename, share, hide or delete it.

Yak's face at the end of a row means that Yak started the thread, not a person (for example from a channel). Threads you may not see are never listed (see [Private threads](#sharing-and-private-threads)).

A thread moves to **Needs you** when something waits on you. The row shows the question or the error itself, and its tooltip has one of these labels:

| Label | Meaning | What to do |
| --- | --- | --- |
| Asked you a question | Yak waits for your answer, or a reply ended with a question | Answer it on the card at the end of the conversation (see [Questions](#questions)) |
| Blocked | The thread is waiting or stopped (a usage limit, no free sandbox, a failed rebuild) | Open the thread and read the card |
| Your token stopped working | The Claude account was rejected or expired | Replace the secret (see [Claude accounts](claude-accounts.md)) |
| Finished, not seen yet | A turn finished since you last opened the thread | Open it. The label clears |
| Held step | Yak's safety check held a step and waits for an answer | Answer on the card (see [Held steps](#held-steps)) |
| N sub-thread(s) need you | A sub-thread under this thread needs you | Open the parent and its stack |

You can also get a push alert for these (see [Notifications](notifications.md)).

### Threads without an owner

A thread that Yak starts by itself, for example from an automation, has no owner. Threads for errors are [in Observations](#errors-yak-works-on) instead. When such a thread waits for a person, everybody on the team sees it in **Mine**, in the group **Without an owner** at the end of the list. It waits for a person when it asks a question, failed, has a pull request to review or is finished. Threads that still work and Yak's own PR checks are not in the group, and a thread where Yak finds nothing to do closes by itself (see [When a thread closes](#when-a-thread-closes)). A thread that is quiet for longer than your "collecting dust" setting leaves the group, unless it asks a question. The group looks at the 100 newest threads without an owner.

Select **Claim** on the row or in the header of the thread to become its owner. The thread then moves to your own groups, asks you from then on, and leaves the group for everybody else. Your first message in the thread does the same. The number on the Threads icon counts a thread only after you claim it. A thread that Yak started, or that somebody handed on, names its owner in the header.

To find every thread without an owner, also the ones that wait for nobody, open **Everyone** and pick **No owner** under **Filter** in the menu of the title.

### Give a thread to somebody else

The owner of a thread can hand it to a teammate: choose **Change owner** in the **…** menu of the header. Anybody can do it for a team thread without an owner. The list holds who can open the thread's repositories on GitHub.

The thread and its sub-threads move to the new owner's **Mine** and leave yours. From then on Yak asks the new owner and tells them when a turn ends, also for what you asked. The awake sandboxes count for them, and a pull request that opens later is assigned to them on GitHub. An open pull request can keep its assignee, so check that one on GitHub. You stay the person who started the thread, and its Claude account does not change. You keep access to a private thread, as a person it is shared with; the new owner can take that away.

To hand over many threads at once, ask Yak in a thread or Claude Code on your computer, for example "make Jane the owner of the threads I started in the last two hours". Claude finds them with `find_threads` and changes up to 50 in one call of `assign_thread_owner`.

### Errors Yak works on

Yak starts a thread by itself when Sentry reports an error, a check fails or a preview does not start. Everybody on the team sees these threads in one place: [Observations](dashboard.md#observations), which has its own button in the sidebar. **Mine** shows an error only when it is yours, when you took part in it or when you snoozed it.

The **Open** view of Observations has these sections:

| Section | Shows |
| --- | --- |
| **Asks a question** | Yak waits for an answer. The row shows the question |
| **Needs a look** | Yak failed, is blocked or paused, has work left without a pull request, or somebody kept the thread open at its merge |
| **Has a fix** | An open pull request |
| **Yak works on it** | A turn runs or waits to start |
| **Fixed today** | The pull request was merged |
| **Nothing to merge** | Threads that ended without a pull request or a question, folded by what started them |

- **Claim** makes you the owner. The error stays in Observations with **Yours** or the name of its owner, and it is in the owner's own list too.
- The column on the right says how many errors have no owner, and narrows the list by where they stand, by repository and by what started them. Choose a line again to take it away. On a narrow screen the same filters are in the menu **Everything** above the list.
- The Observations button in the sidebar and the **Open** tab show how many errors nobody has claimed yet, out of **Asks a question**, **Needs a look** and **Has a fix**. An error that you snoozed does not count.
- **Close all** under **Nothing to merge** closes those threads after a confirmation. Yak closes them one after another. It leaves the threads that a teammate claimed, and a thread that has work again by then stays open.
- Work in a sub-thread counts as work of its error.
- The view shows the 100 newest errors that need something and the 300 newest with nothing to merge.

## The conversation

The first time you open a thread you see everything. When you come back, Yak folds what you have read, so the thread reads as its requests and answers. Select a line to open it. The line stays where it is on your screen when it opens or folds.

| What | How it shows once you have read it |
| --- | --- |
| The steps of a turn, with the short words between them | One line, for example "Edited 5 files, ran 12 commands, read 9 files", with the number of steps and the time. It opens to every step and to the full log |
| The newest reply, and the reply to the newest request | The conclusion, with **Show all** when the reply is long |
| An older long reply | One line with its first sentence |
| What went to a sub-thread and came back from it | One line each, for example "Website asks: ...". Briefs sent together share one line. See [Sub-threads](sub-threads.md) |

While a turn runs, its steps are one line that shows the current step and a clock. Nothing that arrived after your last visit is folded. What people wrote, comments, decisions, answers to questions, failures and replies under 900 characters are never folded. A link to a message opens what holds it.

### Held steps

Yak runs Claude in auto mode. A safety check reviews each step and holds a risky one, for example a push or a public comment after reading untrusted text. A held step shows as a card in the thread, and the thread moves to **Needs you**. While a step is held, only answers to the card reach Yak.

An `rm` that Claude Code flags because a variable in its path could be empty gets no card at first. Yak tells Claude why and asks for a safe rewrite. If such an `rm` is flagged again in the same turn, the card shows. Other flagged deletes get a card at once.

Anyone in the thread with write access to the repository can answer:

- **Allow once** lets this step run. Yak is told "Go on".
- **Allow similar steps in this thread** lets Yak run steps like this one for the rest of the thread. Yak drafts the scope in plain words and you can edit it.
- **Don't allow** stops the step. Yak is told "Don't do that."

A hold from the safety check itself offers only **Allow once** and **Don't allow**. If you type in the composer instead, that closes every open hold of the thread as replied. If a step was held after your page last updated, your message waits in the queue and closes nothing. If two people answer at once, the first answer wins.

Allowed statements are listed under **Allowed in this thread**. Remove one and Yak is told it may no longer do that. They end when Yak starts a new Claude session in the thread. The thread then shows "New session" with the number of allowed statements that ended, and a similar step is held once more.

### Changed Claude settings

Claude may not change its own settings. When `.claude/settings.json` in the sandbox differs from the default branch, Yak stops the turn and shows a card with the change. Yak runs nothing in the thread until someone who can answer held steps picks one:

- **Accept change** lets the same session go on with the changed file. It counts for this thread only, and nothing is committed. A later change stops Yak again, and a new Claude session goes back to the default branch's settings. A change that turns auto mode or hooks off, or that Yak can't read or compare with the default branch, can't be accepted. Neither can a file that was changed and put back, or any other settings file, such as Claude Code's managed settings.
- **Reset settings** puts the file back as it is on the default branch, removes every other settings file, ends the held steps without allowing them, and starts a new Claude session.

When the thread's branch commits the change, revert that commit or merge the change to the default branch first, then reset. A sub-thread that works in its parent's sandbox is reset from the parent thread.

This check runs inside the sandbox, where Claude has root access. It holds only while auto mode holds.

### Questions

A question waits for you on a card at the end of the conversation. In a tall window the card is pinned: it stays above the composer, takes about half of the height at most, and the conversation scrolls behind it. In a short window it scrolls with the conversation. **Pin** and **Unpin** on the card change this until you have answered. A phone has no pin. When the card is out of view, a line above the composer says that a question waits, and **Answer** takes you to it.

- **Yak stopped to ask.** The turn waits for your answer. Go through the questions one by one with **Next**. You can leave a question without an answer. **Send answers** appears on the last question, when you have seen all of them. `Cmd+Enter` (`Ctrl+Enter` outside a Mac) does the same as the **Next** or **Send answers** button, also while you type a note. **Cancel questions** closes the card without an answer.
- **A reply ended with a question.** Select one of the answers, or **Write your own**. Yak sends your answer as your message, and the conversation shows it as a card with the questions. Nothing waits for it, so you can also write something else in the composer. **Not now** puts the card away. When somebody else was faster, Yak still gets your answer as a message and tells you who came first. The next finished turn of the same person replaces it. A turn that Yak starts by itself, such as a walkthrough recording, leaves it there.
- **A sub-thread asked.** The card on the main thread names the sub-thread, for example "Website asks". Your answer goes to that sub-thread, and the others keep working.

With several cards you move between them with the arrows. When several people work in the thread, each of them can answer.

Yak finds the question at the end of a reply with a small model after the turn. Set `YAK_THREADS_FIND_OPEN_QUESTIONS=false` to turn this off.

## The composer

The composer sits under the conversation. It shows **Message Yak**. Press `Enter` to send and `Shift+Enter` for a new line. Attach files with the paperclip, or paste or drop them. The model picker sits beside the attach button.

What a message does depends on the thread:

- **No turn is running.** The message starts a new turn.
- **A turn is running.** The composer reads **Add a message** and the button says **Queue**. The message waits as its own request, and runs when the current work is done. An answer to one of Yak's questions or held steps goes to the running turn at once.
- **The sandbox is rebuilding, the account is busy or the usage limit is hit.** The message is saved and Claude reads it when the turn can start. The composer says when.

Messages that wait show at the end of the conversation as plain text that slowly fades to grey and back. With reduced motion on, the text stays grey. Several from one person share one name, and after the first five the rest fold behind a **Show more** link, except the newest one, which always shows. The bar above the text box says how many wait.

Click a waiting message, or tap it on a phone, to send it into the running turn right away. The text turns solid, and the message becomes a normal one. If the turn cannot take it, the message stays queued and says so. This is offered only while a turn runs. A GitHub review or a set of notes always waits for its own turn.

Point at a waiting message to edit, move or remove it; on a phone the same actions are behind the **…** button. Only the person who wrote a message can change its text, and pressing the up arrow in an empty text box edits the newest one. Messages that came from Slack, Linear or a GitHub review while a turn ran show too, marked "via Slack" and so on. Anyone who can drive the thread can send or remove them, but their text cannot be edited here. An open thread page updates when a message is queued, changed, removed or taken in.

| Control | What it does |
| --- | --- |
| **Send** | Sends the message. While a turn runs the button says **Queue** and the message waits for the next turn |
| **Stop** | Appears while a turn runs. Ends the turn now |
| **Keep going** | Appears on the "Paused" card after the runaway guard. Starts a new turn with fresh limits |
| `/clear` | Send `/clear` as the whole message to start a new thread continued from this one. It keeps the repository, branch, owner and visibility, and starts a fresh Claude session. This thread stays open and unchanged. You must **Stop** a running turn first. It is refused while a decision waits for an answer: answer or withdraw it first |

While the thread is on a computer, a card with the way back stands in place of the composer (see [Teleport](teleport.md)), and waiting messages stay in the conversation until the thread is back. The composer is disabled, with a short reason, when the thread is closed, or when sending is paused until a problem is fixed.

### When a turn ends

A turn does not end the moment Claude writes its answer. Yak waits 30 seconds with no activity, and it never ends a turn while Claude has a tool call or a background task still running. During this window the header still shows **Working** and **Stop** stays visible. A message you send in that window is handed to the running turn instead of starting a new one. After the window the turn ends and the sandbox can pause. You can change the 30 seconds with `YAK_THREADS_TURN_GRACE_SECONDS`.

When the turn ends and a request is waiting, Yak waits a further 2 seconds so messages that arrive together are not split across turns, then starts the next request. You can change the 2 seconds with `YAK_THREADS_WAITING_REQUEST_GRACE_SECONDS`.

## Statuses

The pill beside the thread title shows what the thread is doing. It shows nothing when the thread is idle.

| Status | Meaning | What to do |
| --- | --- | --- |
| Working | A turn is running | Wait, steer, or **Stop** |
| Rebuilding | Yak is bringing the sandbox back | Wait. Your message is saved |
| Rebuild failed | A rebuild step failed | **Retry from this step** (see [Sandbox lifecycle and restore](#sandbox-lifecycle-and-restore)) |
| Waiting for the account | The account is already running its most turns at once | Wait. You see your place in line |
| Waiting for a sandbox | Every awake sandbox slot is in use, or you used your share | Wait. Yak starts the thread when a slot frees up |
| Token problem | The account token was rejected or expired, the account hit its usage limit, or a credential was exposed | Read the card. The owner of the account replaces the secret, or you switch the thread to another account on the card (see [Switch the account of a thread](claude-accounts.md#switch-the-account-of-a-thread)) |
| Stopped | The runaway guard stopped the turn | Select **Keep going** or send a message |

## The runaway guard

Yak stops a turn that runs too long, so a loop cannot use up your plan.

| Limit | Default | Config |
| --- | --- | --- |
| Steps (assistant messages) in one turn | 300 | `YAK_MAX_TURNS` (`yak.max_turns`) |
| Minutes of wall clock in one turn | 240 | `YAK_THREADS_TURN_WALL_CLOCK_MINUTES` |

When a limit is hit the status becomes **Stopped** and the conversation shows a card titled **Paused at 300 steps** (or **Paused after 4 hours**). Select **Keep going** to start a new turn with fresh limits, or send a message. A person who can drive the thread sees the button.

![The runaway guard card with its button](screenshot-thread-guard.png)

## The thread page

The header shows the title, the status and who can see the thread: **Only you**, **Team** or **Shared with 2 people**. Select that to change it. Next to it stands only what helps now, such as the pull request once there is one. The **…** menu has the rest: **Star thread**, **Snooze**, **Rename**, **Link a Linear ticket**, **Teleport to your computer** (or **Teleport to Yak**), the links to copy and the ways to close the thread. A linked ticket gets a button of its own. The project of the thread stands above the title, with a menu to move the thread (see [Projects](projects.md#move-a-thread)).

Panels sit in two places.

- The right sidebar has **Environment**, **Stack**, **Changes**, **PRs** and **Details**.
- The dock opens beside the conversation. **Preview** and **Terminal** always have a tab in the header. **Files** gets its tab with the first changed file, and **Feedback** with the first check, the first review or the first comment of a person. **Subagents** and the views without a tab open from the **…** menu, and have a tab until you close them.

Drag the line between the conversation and the open view to share out the room. With the keyboard, move the focus to the line and use the left and right arrow keys. Double-click the line to go back to 380 px. This browser remembers the width, for every thread and idea. `Esc` during a drag puts the line back. The conversation keeps at least 320 px and the view at least 400 px. In a smaller window the conversation gives way first, and your width comes back when there is room. Where even both minimums do not fit, such as at 900 px beside the thread list, the two share the room.

### The side panel

The overview rail reads in this order: **Now** and next (the plan, when there is one), **Pull requests and links**, **Source** (the email, Slack message or Linear issue the thread came from, with a link), **Runs on** (the Claude account, and **Change** to [switch it](claude-accounts.md#switch-the-account-of-a-thread)), **People** (who can see it and who started it, once) and the **Walkthrough** video card. **Sandbox and run details** are folded under one line. A row with no value is left out.

A thread list stays beside an open panel from 1440 px. Below that the right rail folds first, then the list; the rail comes back as an overlay from its toggle. The right rail stays beside an open panel from 1680 px.

A sub-thread opens beside its main thread from 900 px: the dock shows the sub-thread's page in a frame (`?panel=1`) with tabs for its siblings and **Open as page**. A file, a shared page, the app or the subagents of the sub-thread open in the same frame, in place of the conversation or beside it when the frame is wide enough; **Back to the conversation** or `Esc` closes them. The faces of the people who have the sub-thread open show in its header. Links to other pages open in the full window. Below 900 px a sub-thread opens as its own page, which shows **Part of** the main thread and the sibling tabs.

### Environment

Shows where the thread runs: the sandbox state (Running, Starting, Paused, Stopped, Being removed, Removed), **Started on** (when it began on your computer), **Branch** (with a copy button), **Pull request**, **Deployment** (the branch deployment, see [Previews](previews.md#branch-deployments)), **Preview**, **Terminal**, **Account**, **Started by** and **Repositories**. A **Capacity, what is full** block shows turns on the account, awake sandboxes and your share when a limit applies. While the sandbox rebuilds it shows the step and **Retry from this step**.

### Changes

Shows the diff of what Claude changed, per repository. Pick a repository tab, filter files (press `/`), move between files (`j` and `k`), switch **Unified** or **Split**, and mark files as viewed. A pull request button, **Open PR**, sits at the top (see [Open a pull request](#open-a-pull-request)).

Limits: a diff over `YAK_THREADS_DIFF_MAX_BYTES` (1,048,576 bytes) is cut and some files are listed without their changes (**This diff is large, so some files are listed without their changes.**). Binary files show as **Binary file**. A **Context** repository shows a notice that its edits are discarded and offers to turn it into a repository with changes. Until Claude edits something the panel says **No changes yet**.

![The Changes panel with the file tree and a diff](screenshot-thread-changes.png)

### PRs

Appears only when the thread has more than one repository or more than one pull request. Shows one card per pull request with its CI state (**CI passing**, **CI failing**, **CI running**, **Merged**, **Closed**). On a failing check, **Ask Yak to fix** sends the failure to Claude. A suggested merge order lists which pull request to merge first. You can reorder it. Yak merges only when a person asks (see [Merge a pull request](#merge-a-pull-request)). See [Multi-repo threads](multi-repo.md).

### Details

Shows who owns the thread (**Owner**), since when, the **Account**, and any **Held events** waiting while the thread is away. Teleport is in the **…** menu of the header. See [Teleport](teleport.md).

### Stack

Lists the sub-threads of this thread, lets you **Add a sub-thread** and **Stop stack**. See [Sub-threads](sub-threads.md).

### Preview

Runs the branch's app in an iframe, with phone, tablet and desktop widths. The **Requests** switch opens a client for the app's API. See [Previews](previews.md) and [Requests](previews.md#requests).

### Files

Browse the sandbox files and edit text files in the browser. Switch between **Repository** and **Whole sandbox**. With several repositories, **Everything** has a tab for each one; the files of a repository other than the main one are read only. Save with `Cmd+S`.

- Only people who can drive the thread can save.
- Binary files are not shown. A file over `YAK_FILES_MAX_EDIT_BYTES` (1,000,000 bytes) is **Too large to edit in the browser**. The tree lists at most `YAK_FILES_TREE_LIMIT` (2,000) entries.
- If the file changed in the sandbox after you opened it, the save is refused and you compare **Your version** with **Yak's version**.
- After a save, Claude is told: "You edited path. Yak reads the change at its next step."
- System folders are read only. You can change anything under the home folder and the workspace.
- Files are unavailable while the thread is on your computer, closed, or has no sandbox. If the sandbox is stopped, opening Files wakes or rebuilds it.

### Terminal

A shell in the sandbox, in tabs. You need to be able to drive the thread. Opening a terminal wakes a paused sandbox, and an awake sandbox counts toward the awake limits. If every slot is taken, the terminal says **Waiting for a free sandbox** and opens when one frees up. It is unavailable while the thread is on your computer, closed or destroyed. The shell runs as a user of your own, without `sudo`, and git and `gh` act as your linked GitHub account while it is open (see [SSH](ssh.md#pushing-to-github)). To use your own terminal or editor, see [SSH](ssh.md).

### Subagents

Shows the subagents Yak started in this thread, as a tree. A subagent works on the same branch and the same files as the thread. A sub-thread is something else: see [Subagent or sub-thread](concepts.md#subagent-or-sub-thread).

Select one to follow its work as a conversation: the task Yak gave it, its steps as they happen, what it says, and its report. **Full log** opens every step with its output. **Stop subagent** also stops the subagents it started. While it runs you can send it a message, which Yak passes on. After it has ended, write to Yak in the thread instead.

## Open a pull request

Yak opens pull requests for review. You decide when.

1. Open the **Changes** panel.
2. Select **Open PR**. If the thread has several changing repositories, Yak opens one pull request per repository that changed, and links them.

Anyone who can see the thread can open the pull request. Yak never merges on its own. You merge on GitHub, from the pull request menu, or by asking Yak to merge once CI passes (see [Merge a pull request](#merge-a-pull-request)).

Every open pull request in the menu has an **Open review** button to its [review page](dashboard.md#review-a-pull-request), also while it is a draft. On your own pull request the button says **Self-review**, and **See your self-review** once you did it for the newest commit. After the merge it says **See the review**. With several pull requests, each row has a **Review** button. A pull request in a repository whose review page you cannot open has none.

A thread can also continue a pull request that a person opened. When the commits of the thread build on the last commit of an open pull request in the same repository, Yak links that pull request to the thread after the turn. It then shows with the other pull requests, Yak pushes new commits to its branch, and a failed check starts a turn to fix it. Yak never pushes by force to that branch. It keeps the description, and only adds the list of related pull requests at the end when the thread has more than one. A pull request from a fork, or one that belongs to another thread, is not linked. The same goes for a protected branch and a branch that other pull requests merge into. A thread that only reads a pull request does not get linked to it, and a private thread gets linked only after its owner publishes it.

## Merge a pull request

Yak merges a pull request only when a person asks, and always with that person's own GitHub account, so GitHub applies their rights and the repository's rules. Connect your GitHub account first under **Settings**.

### Merge now

Open the pull request button in the thread header. When GitHub lets the pull request merge, the green button says what it does, such as **Squash and merge**. The arrow next to it picks the method; a method the repository turns off is listed as **Off in this repo**. When something blocks the merge, the button reads **Merge…** with the number of blockers, and opens a list with a fix for each one.

An idea has no pull request button in its header. There, **Merge** on a pull request card or in the bar above the message box opens the same list.

### Merge all

When two or more pull requests of a thread and its sub-threads are ready, the bar above the message box shows **Merge all** with their number. It opens the list first, so you see what merges and in which order. Press **Merge all** in the list to start.

A pull request is included when Yak's check and the required CI passed, and GitHub has every approval it needs. A repository where Yak's check is off needs only CI and approvals. A pull request that is not ready stays open, and so does one that the plan says must merge after it. The list says why each one stays. If GitHub refuses a merge, Yak stops there and leaves the rest open.

### Keep the thread open after a merge

A merge of the last open pull request closes the thread, unless more is to do. The menu has a button for each:

- When Claude knows of more work in this thread, the menu says what is still to do. The green button is **Merge and continue**, and **Merge and close thread** is below it.
- Otherwise the green button is the usual merge, which also closes the thread, and **Merge and keep open** is below it. Yak then waits for your message.
- When other work holds the thread open, for example another open pull request or a sub-thread that works, there is one button and the menu names the reason.

Your click counts more than what Claude says. It also counts when you chose with **Merge when ready** and somebody merges on GitHub first. When nobody chooses, for example for a merge on GitHub or one that Yak makes because you asked in the thread, Claude's word decides. Claude records the work with the `set_remaining_work` tool and clears it when nothing is left. You can also ask for it: "keep this thread open after the merge".

When Claude has recorded work and the last open pull request is merged, Yak starts the next turn on that work by itself. The thread shows "Yak continues after the merge" with the work. Good to know:

- Any merge does this: one in Yak, one that waited for CI, and one on GitHub. Only **Merge and close thread** stops it. When the last open pull request is closed without a merge, Yak waits for you.
- If a turn still runs at the merge, Yak continues once that turn is done. If that turn fails or you stop it, Yak waits for you. If a question is open, answer it: Yak first works with your answer, and then continues.
- A message that you send after the merge takes the place of the automatic start, also when you send it into a turn that still runs. A message that waited before the merge goes first, and Yak continues after it.
- The turn runs in the name of the person who merged, if they also asked for the last turn in the thread and nobody else asked or commented in it. Else, and when an alert started the thread or Yak worked on failed CI or on a comment on the pull request in it, it runs in nobody's name and uses no personal connections.
- When the thread cannot run a turn yet, for example because of a usage limit, the start waits in the queue.

### Merge when ready

You can arm a merge instead of waiting yourself. Yak then merges the pull request with your account as soon as its CI passes and, when Yak checks it, its check is done.

There are two ways to arm it:

- **From the pull request menu.** While CI still runs, the main button reads **Squash and merge when ready** (with the method you picked). When the pull request can already merge, the same choice is at the bottom of the method menu. You choose here too whether the thread stays open after the merge.
- **By asking Yak in the thread**, for example "merge this once CI passes". Yak arms the merge for you with the `merge_pull_request` tool. Only a request typed in Yak or sent from Slack by a person counts. Text in an issue, a pull request, a comment, a web page or a file never arms a merge. If you have not connected GitHub, Yak asks you to connect it first. When Yak still has commits to push in that turn, the merge waits for the commit Yak pushes. You can name any pull request that you may merge on GitHub: see [Pull requests outside the thread](#pull-requests-outside-the-thread).

A merge you arm never bypasses the rules of the repository. When someone still has to approve the pull request, Yak holds the merge, also when you are an admin on GitHub. Yak does not bypass a rule for you, even if you ask. Only you do that, with **Bypass and merge** in the pull request menu, when GitHub gives you that right.

An armed merge shows as a card in the conversation and in the pull request menu. The card says who armed it, which commit merges, and has **Cancel**. Anyone who can drive the thread can cancel it.

#### While Yak checks

While Yak checks the pull request or fixes its findings, the main button reads **Tell me when ready**. That does not merge: Yak tells you when the pull request is ready, and you merge it. **Merge now** below it merges at once and stops a fix that is running.

A merge you armed before Yak started its check waits until the check is done:

- Yak's own comments, checks and fix commits do not pause it. A person's still do.
- When Yak pushed fixes since you armed it, Yak does not merge. It says the pull request is ready, so you can look at the fixes first.
- An open question, a fix that failed, or a fix somebody stopped keeps it waiting.

#### What Yak merges

The merge is pinned to the commit that was the head of the pull request when you armed it. Yak merges that commit and nothing pushed after it.

Yak merges once:

- every required CI check passed, or every CI check when the base branch requires none,
- Yak's check is done, when Yak worked on it since you armed the merge, and
- nothing in the lists below happened since you armed the merge.

A pull request with no CI at all waits 3 minutes for CI to report a check, then merges.

#### Paused: something new came in

Yak pauses the merge, does not merge, and tells you what came in when one of these arrives after you armed it (except Yak's own [while it checks](#while-yak-checks)):

- a comment on the pull request, from anyone, Yak included,
- a review or a review comment, also an approval,
- new commits on the branch, from anyone, Yak included.

The card quotes the comment or review, or names the commits, and offers:

| Button | What it does |
|---|---|
| **Cancel** | Ends the merge. |
| **Ask Yak to address it** | Sends Yak a request, in your name, to address what came in, and arms the merge again for the commit Yak pushes next, or for the current commit when Yak's turn ends without a push. |
| **Merge anyway** | Arms the merge again from now: for the same commit after a comment or review, for the new head after new commits. It still waits for that commit's CI. |

#### Held: address it first?

Yak holds the merge and asks whether you want to address it first when:

- a required check fails (any check, on a base branch that requires none),
- a reviewer requests changes,
- the branch conflicts with its base, or is behind it,
- the pull request is a draft,
- CI passed but the repository still requires an approval,
- GitHub keeps blocking the merge for another reason, such as a repository rule; the card names it.

The card offers **Cancel merge** and **Fix, then merge** (**Address, then merge** for requested changes). That sends Yak a request in your name and arms the merge again for the commit Yak pushes next. If Yak decides nothing needs to change and pushes nothing, the merge arms on the current commit 5 minutes after Yak's turn ends. A draft, a missing approval and another GitHub block only offer **Cancel merge**: mark it ready, get the approval or clear the rule, then merge from the menu or arm the merge again.

A merge that waits for an approval is held only once CI is done. The approval itself is a review, so an approval that arrives while the merge is still armed pauses it like any other review, and **Merge anyway** goes ahead.

#### Pull requests outside the thread

Ask in any thread to merge a pull request of a sub-thread, of another thread, or one that no thread works on, for example "merge acme/web#42" or "merge all the sub-threads' pull requests". Yak merges it with your account, under the same rules. GitHub decides whether you may merge it, and Yak's GitHub app must be installed on the repository.

- The card shows in the thread where you asked, and names the repository. It quotes a comment only from the thread's own repository or a public one, because not everyone in the thread may be able to open the other repository.
- The card has no **Ask Yak to address it** or **Fix, then merge**, because this thread does not push to that pull request. Ask in the thread that works on it.
- When you have no write access, or GitHub does not show you the pull request, the card says so and nothing merges.
- A thread that works in a public repository merges only in that repository and in other public ones.
- Yak decides from your message which pull requests you mean. Name them when you want to be sure.

#### When it ends

- **Merged**: the card says "Merged #418 as Jane Cooper", with the commit, the method and whether the branch was deleted.
- **Cancelled**: by a person, because the pull request was closed or merged by someone else, or because a newer merge replaced it.
- **Ready to merge**: you asked to be told, or Yak pushed review fixes after you armed it. Merge it from the menu.
- **Expired**: it was not ready within 24 hours, so Yak stopped waiting.
- **Could not merge**: GitHub refused the merge (the card quotes why), or your GitHub token stopped working and you need to connect again.

Nothing starts a paused or held merge again by itself. Only a person's choice does.

#### Notifications

Each pause, hold, failure and expiry, and "ready to merge", goes to the person who armed the merge as a push, and as a Slack direct message, or an email when they have no Slack direct messages or Slack does not take the message. A merge sends a push. For a private thread that read a connection with sensitive data, the push and the email name nothing from the thread.

#### How Yak notices

GitHub tells Yak about every comment, review, push and CI result, and Yak looks at the armed merge right away. A check every minute catches anything a webhook missed. Right before it merges, Yak reads the pull request again as you and looks for new comments, reviews and commits, so a comment that arrives a moment before CI goes green still pauses the merge.

## Sharing and private threads

A thread started on Yak is visible to the team by default: to everyone who can open its repositories on GitHub. The header says so beside the title; select it to change that. Only the thread's owner can open the dialog. Nobody is read-only: whoever can see a thread can send messages, stop Claude and manage the queue. The people you pick can do everything you can in the thread except change who it is shared with: ask Claude, use the terminal, open a pull request, close it and delete it. Their requests use your Claude account. Sub-threads follow their parent. The list of people holds only who can open the thread's repositories on GitHub.

| Share mode | Who can read | Who can send messages |
| --- | --- | --- |
| **Only me** | Only you | Only you |
| **People I pick** | You, and the people you pick (the whole conversation, the changes and the details) | You and the people you pick |
| **Everyone on the team** | Anyone with a Yak account on the team | Anyone on the team |

A thread in a [project](projects.md) is always for the team.

A private thread (**Only me** or **People I pick**) is hidden from everyone else, administrators included. It does not appear in their list. The thread shows a **Private** badge.

A signed-in teammate who opens the link of a private thread sees that it exists and who owns it, but not its title, repository or content. They can select **Request access**. The owner gets an email, the thread moves to **Needs you** in the owner's list, and a card at the top of the thread offers **Give access** and **Decline**. Access covers the thread and its sub-threads and is the same as **People I pick**. A link to a file in the thread shows the same page, and opens the file once the owner gives access. After a decline, the person can ask again the next day. Someone who is not signed in only sees the sign-in page.

The dialog says so when the thread has API responses: sharing shares their bodies and headers. It also warns when Claude opened files whose names look like secrets. Yak does not remove secrets from transcripts, so everyone you share with can read what Claude saw.

**Open PR** works the same in a private thread as in any other: one click pushes the branch and opens the pull request, with a description of the change. The conversation itself stays private.

Before that, nothing of a private thread goes to GitHub, and the GitHub token in its sandbox can only read. When a thread becomes private, Yak takes the token that could push out of the sandbox and ends it at GitHub. Only the owner can publish it, also when the thread is shared with other people. Claude commits in the sandbox, and a card says that the commits wait: "Publish 1 branch to GitHub?". A sandbox with such commits can stop, but Yak never removes it until you publish the work or delete the thread. You are asked once. The answer also covers the thread's sub-threads and the pushes after it. A thread that you move to your computer travels through its branch on GitHub, so the move pushes that branch. Until the thread is published, only its owner can move it. No shell opens in a sandbox that still holds a token that pushes: the terminal, SSH and a teleport say "Yak could not lock the push right of this private thread, so no shell opened. Try again in a minute."

![The Share this thread dialog with the three modes](screenshot-thread-share.png)

## Who asked for what

Several people can work in one thread. Once a second person has asked, steered or stopped Claude in a thread, Yak marks the work that follows with the person it was for. Work from before that moment stays unmarked, and a thread with one person never shows these marks.

| Mark | Where | Meaning |
| --- | --- | --- |
| **for Jonas** | On each of Claude's replies and in the footer of the run | The person whose request Claude was working on. |
| **steered by Priya** | In the footer of the run | A person who sent a message into that run while it was running. |
| **stopped by Priya** | In the footer of the run, and as **Stopped · by Priya** in the Status row of the rail | The person who stopped that run. |
| **asked by Jonas** | On the card of a shared file and on each of its versions | The people whose request produced that version. |

When a person stops Claude, or removes another person's waiting message or switches it between queue and steer, the conversation shows a short line that says so, for example **Priya stopped Yak**. Anyone who can see the thread can do these things. The line records who did.

Each person has one colour per thread, shown as a ring around their avatar, so the same person looks the same in every mark.

Claude is told who is speaking too. Every request reaches Claude with the name of the person who sent it. A name that comes from Slack, Linear or GitHub and is not linked to a Yak account is passed on as not verified.

A thread runs on one Claude account for its whole life, whoever sends the request. Once a thread has several people, the **Account** row in the rail says whose account that is: "Runs on Priya's Claude account. Requests from everyone use it."

Limits:

- A file from before these marks existed, or one that a retry, research or agent run saved, shows no **asked by**.
- Messages that arrive from Slack, Linear or GitHub while Claude is working are handed to Claude together when the run ends. That next run shows a **for** mark only when all of them come from one person with a Yak account. A reply that arrives while Claude is idle is marked with its sender, by name and in a neutral colour when the sender has no Yak account.

## Who is here

While someone else has a thread open, the header shows the faces of everyone present (you first, at most four, then a count), and the open thread's row in the sidebar shows them too. With nobody else there, nothing shows. Opening a thread does not make a person a participant; only asking, steering or stopping does.

While a teammate types a request, "Jonas is writing to Yak" appears at the top edge of the composer. Yak never shows what a person is typing to Claude before they send it. The signal carries no text, is not stored, and goes away a few seconds after the last keystroke, when the message is sent, or when the teammate leaves.

Hovering Stop says whose work it would end and who is here, for example "Stops Yak's work for Jonas" and "Jonas and Priya are here". A thread with one person shows no hint.

All of this needs realtime (Reverb) to be configured. Without it the thread works as before and shows none of it.

## Asking Claude: steer and queue

When several people work in one thread, Claude works for one person at a time. A message sent while a turn runs waits as its own request, and a click on it sends it into the running turn. A message from anyone else, and every message from Slack, Linear or a GitHub review, waits as its own request with its sender's name on it. A message that answers one of Claude's questions counts only from the person Claude works for. When Claude works for a Slack, Linear or GitHub sender without a Yak account, the one Yak person in the thread steers and answers, until a second Yak person works in it.

- **One turn per request.** Yak starts each waiting request as its own turn, in order, after the 2 second settle time (`YAK_THREADS_WAITING_REQUEST_GRACE_SECONDS`). Requests are never merged.
- **Agents finish first.** While a request waits, Claude's own agents keep the turn open until they are done.
- **The queue.** The row **Working for** above the composer names the person and their request. The waiting requests stand at the end of the conversation under the sender's name, each with a **Move up** button. When the account belongs to someone other than a requester, a line says whose Claude account the thread runs on.
- **Handover.** When Claude starts the next request, the conversation says **Now working for** the person and how long the request waited. The person also gets a push notification.
- **Pause and Resume.** After a stop or a failed turn, the queue pauses and shows **Paused by Priya** (or **Paused**), with **Resume** for anyone who can drive the thread. When a request waits and nothing runs or holds the queue, the row shows how many requests wait and **Resume** starts the next one. A block such as the usage limit pauses the queue too; the queue resumes by itself when the block clears, and the handover line says why. Fixes of findings are the exception: after a usage limit they wait for **Continue** (see [Pull request checks](pr-review.md)). A restore that gives up waiting for a sandbox leaves the queue waiting, with **Resume** on the row. A wake from the terminal, the preview or `yak ssh` restarts a queue that is not stopped or paused, as long as the last turn completed: after a stop or a failed turn the waiting request stays waiting. A request sent directly after a stop runs on its own, and the paused queue stays paused. `/clear` carries waiting requests to the new thread.
- **Reorder and remove.** Anyone who can drive the thread can move a request up or remove it. The conversation records who moved a request up, and who removed someone else's request. A click on a waiting request adds it to the current work while a turn runs.
- **Models.** Only the person Claude works for can switch the model of the running turn. A waiting request keeps the model it was sent with.

A person working alone gets no extra lines in the conversation, and no push is sent. A stop or a failed turn does not pause their queue: the waiting request runs after their next turn, or at once with **Resume**.

## Comments

The composer has a second mode next to **Ask Yak**: **Comment**. A comment is a message for the team. Claude reads it as context and does not act on it. The switch shows once a second person takes part in the thread or has it open; a person working alone sees no switch and no extra request.

- **A comment never asks.** It does not start a turn, does not steer a running turn and does not answer one of Claude's questions. It counts as taking part in the thread, not as a request: it adds no "Requested by" name and no queue row.
- **What Claude gets.** At the start of its next turn, Claude receives the comments made since its last turn, each with its author's name, and is told to use them as context only. Comments are never delivered into a turn that is running.
- **Comments stay in the thread.** They are not used in pull request text and are not copied to Slack or Linear. To get a point into a pull request or a reply, ask Claude to include it.
- **Mentions.** `@Full Name` in a comment notifies that person if they can see the thread. A typed first name (`@Jonas`) notifies when exactly one person who can see the thread has that first name; with two, only the full name works. `@Jonas Berg` does not notify Jonas Lund when Jonas Berg is another Yak user, even one who cannot see the thread. Typing `@` opens a menu of the people who can see it. The **Mentions** switch in the notification settings turns the push off.
- **Limits.** A comment has no files, model or slash commands, and cannot be edited or removed. The first comment in a thread says "Yak reads this as context and does not act on it".

## Arriving late, coming back

This shows only in a thread where a second person has taken part. A person alone sees no line and no card. In every thread, alone too, the page tells Yak once more that you looked when you leave, so the position it keeps is where you left.

- **Unread line.** The conversation marks where you left ("New since you left at 2:55 PM"). "Left" means you opened another page, hid the tab or closed it. While the tab is hidden nothing more counts as read; when you come back to it, the line and the card show what happened while it was hidden.
- **Recap.** A card above the composer lists what happened since you last saw the thread. Each request shows who asked, what was asked (the first line, cut at about 80 characters) and how it ended: Claude's own closing line, or who stopped it. It also lists comments from others, messages from others since you left (late replies after a run ended, and steers that reached a run while it worked), and notes they left that nobody sent yet, what waits in the queue and what Claude is doing now. Yak builds it from stored records. Claude does not write it, so it costs nothing and cannot be wrong about who did what.
- **Jump to first unread** scrolls to the line. **Dismiss** hides the card for this visit.
- **First visit.** A person who opens a shared thread for the first time gets "Catch up" with the latest items, and no line, because everything is new.
- The same card serves a person who joins a live session and a person who returns the next day.

## Notes on code

A note is a comment pinned to a line or a range of lines. Notes are for Claude: you collect them, send them as one request, and see what became of each one.

- **Make a note.** In the Changes view, select a line or a range in a diff (click a line number, shift-click to extend it). In the Files view, select text in a source file. Press **Add note** and write what you want. **Add to list** saves it with the others, and **Send now** sends only this one at once and leaves the list as it is. A note exists once you save or send it; an unsaved draft is never stored. Notes can be made on the thread's own repository, in the diff and in the Files view's repository scope, while the thread is open. Context repositories and the whole sandbox do not take notes.
- **States.** A note is *ready* until it is sent, *sent* while Claude works on it, and *done* when the turn ends. A ready note whose lines have moved or gone is *outdated*: it is not sent, and its author can remove it.
- **The tray.** The notes you can send collect in a tray at the foot of the Files and Preview views ("3 notes for Yak"). **Send to Yak** sends every ready note as one request. The tray then says "Yak is working on 3 notes", or "3 notes wait in the queue" when Claude is busy with something else. A set is always its own request: it waits in the queue behind the running turn, even for you, and it cannot be edited or switched to "Add to the current work" while it waits.
- **Outcomes.** Claude reports each note as done or not done, with one line. The pin turns into a check or a dash, the note set in the conversation shows the line ("Not done: The name is public API."), and code Claude wrote for a note carries a small dot ("from note 2"). If Claude finishes without reporting on a note, the note shows done with "Claude did not report on this note". If the turn is stopped or fails, notes Claude had not reported on go back to ready, so they reappear in the tray.
- **Moving with the code.** After each capture of the diff, Yak finds a ready note's lines again nearby. If it cannot, the note turns outdated. Sent and done notes keep their last place.
- **Alone and with others.** Alone, notes are numbered and neutral: no names, no colours, no "asked by". Once a second person takes part, each pin, row and dot shows who wrote the note ("asked by Priya"), in their colour, and the recap lists a teammate's ready notes made since you left. A person who sends the set is the one who asked; the authors of its notes count as requesters too, so notes count for "Requested by", for the co-owner check on a pull request, and for the push when the turn finishes.
- **Phone.** The conversation on the phone shows the note set as a card with numbers only; notes are made on the web.

## Shared files in Preview

Preview holds everything rendered. A shared HTML file opens inside the dock as another target in the target switcher, next to the running app and any sub-threads. Yak serves it as a preview of that file. **Open** on a shared file card, the Overview rail, or a note's **Show pin** opens it in the dock; **Open in a new tab** stays for a full-page view. On a phone the card keeps opening a new tab.

Files holds source and diffs. A shared HTML file shown there links to its rendered view with **Open in Preview**.

- **Add note.** Press **Add note** (key **N**) to enter note mode. The element under the pointer gets an outline, and a click pins a note to it. In note mode the page gets no pointer or mouse events of its own, so nothing in the file reacts to your click. **Esc** leaves note mode.
- **Anchors.** A note on a rendered file keeps the file, its version, a selector, and the element's text. When Yak collects a shared HTML file it adds `data-yak-id` to elements, derived from their content, in its own kept copy. Claude is told to keep ids it finds. Since Yak's ids are only in its own copy, Claude reads each note's place as the element's tag and its path in the file (for example `body > main:nth-of-type(1) > section:nth-of-type(2) > div:nth-of-type(2)`), or as the `data-yak-id` when Claude's own file has that id. When a new version arrives, Yak finds the element again by id, then by selector, then by text. A note on an element that no longer exists is marked outdated and is not sent. Yak adds the ids in a separate PHP process with its own memory and time limits; a file over 32 MB, or one that process cannot finish, is kept without ids, notes on it anchor by path, and its ready notes stay on the version they were pinned on.
- **Versions while Claude works.** A file of any type that Claude creates or changes under `.yak-artifacts/shared/` becomes a version within seconds, not only when the turn ends, also when a shell command or a script writes it.
- **Versions.** A file that changed has a version menu in its bar. It lists every version, newest first, and opens the one you pick. An earlier version is there to look at: notes go on the latest one. A version that Yak did not keep is listed as **not kept** and cannot be opened.
- **The frame.** The file runs in a sandboxed frame with an opaque origin. It cannot reach Yak, its cookies or its API; it only talks to the page through messages that the page checks.
- **Alone and with others.** Alone, pins are numbered and neutral. Once a second person takes part, pins and the bar show who wrote each note and who asked for the version.

## API requests in the conversation

In a repository with an API app, Claude proves an API change by sending requests to the running app and the conversation shows them as one card per turn. A line is a request with its status against the expected one; a click opens it in Preview on Requests, where you can change it, send it, compare responses and leave a note for Claude. See [Requests](previews.md#requests).

## Notes on the running app

When the install allows it, the running app in Preview takes notes like a shared file. Yak's preview proxy adds one script tag to the app's HTML pages; the script lets you pin notes to elements of the app. With the install setting off (the default), nothing about this shows anywhere.

- **Add note.** Press **Add note** (key **N**) on the running app. The element under the pointer gets an outline, and a click pins a note to it. In note mode the page gets no pointer or mouse events of its own. **Esc** leaves note mode.
- **Anchors.** A note on the running app keeps the page path, a selector, the element's text and the frame width. Pins show on the page they were pinned on.
- **A picture of the page.** After a note is saved, a browser in the thread's sandbox opens that page at that width and Yak draws a marker on the element. The picture is kept with the thread's attachments, is visible to everyone who can see the thread and is deleted with the thread. It is likely signed out, because that browser has no session in the app, so an app behind a login shows its sign-in page. A note is kept when the picture fails.
- **Not everywhere.** Desktop Safari gets no notes on the running app; the Preview tab says so and offers the preview in a new tab. An app whose content security policy allows scripts only by nonce gets no notes either, unless its repository turns on **Allow notes on apps with a nonce-only policy** (off by default). That setting adds Yak's own script allowance to the app's policy inside the preview, which weakens the policy there. When notes are not available the Preview tab says why and names the setting.
- **What passes unchanged.** HTML downloads and non-HTML responses pass through untouched. An upstream that compresses its response anyway gets no script.
- **Alone and with others.** Alone, notes are numbered and neutral and store nothing extra. With a second person on the same app, their pointer and the names on notes appear as on a shared file; following a teammate follows the page address only.

## Clashes and decisions

The normal answer to two requests is the queue: the second waits and runs after the first. Only when a waiting request would undo or contradict a request another person already had done does the thread stop and ask.

- **Detection at the handover.** When Claude starts a waiting request, it checks it against the requests already finished in this thread. If doing it would undo or contradict a completed request from another person, Claude changes nothing, raises a decision and says that it did. It does not do this for a person's own earlier requests, for requests that fit together, or for stopped and failed requests.
- **The decision card.** The conversation shows a card with both requests and their authors ("Jonas's request would undo Priya's"), one sentence on why they clash, and the choices. It stays open until someone decides ("Open until someone decides"). Typing a message does not answer it. Anyone in the thread can answer, and the card then shows who did. Anyone who can drive the thread can instead **withdraw** it before anyone answers: the held request then runs as written, with a withdrawn card in front of it, and the card shows who withdrew it. A withdrawn decision cannot be answered or withdrawn again.
- **Choices.** "Jonas's first" and "Priya's first" always. "Build both" only when the earlier request wrote a shared file. For code changes the card says: "For code changes, pick whose request goes first." Either of the first two runs the waiting request next. "Jonas's first" tells Claude it may undo Priya's earlier request. "Priya's first" tells Claude to do Jonas's request only as far as it keeps what Priya's request did, and to say what it left out. Claude is told not to raise the same clash again.
- **Build both.** Claude writes two new shared files in one turn, named `.variant-a` and `.variant-b` (`board.html` gives `board.variant-a.html` and `board.variant-b.html`). A is the file as it is now, for the first request; B does the second. Preview shows one at a time on the original file's target, each with its author, and **Side by side** opens both over the whole window. People can pin notes on either one and mark a preference. A preference shows as a named chip ("Priya prefers B") and never as a count. **Pick A**, **Pick B** or **Mix the two** (with a typed instruction) settles it. The conversation records the outcome in one line, both variant files stay as files of the thread, and the new version reads "asked by" both people.
- **Raise one by hand.** Claude can miss a clash, so any person can raise a decision on a waiting request from the queue (**Raise a decision**, with a reason of 3 to 300 characters). The card is the same. A set of notes and a request from a channel that starts its own task cannot be held.
- **The queue while a decision is open.** The queue is paused ("Paused: waiting for a decision"). Resume is not offered, and the held request cannot be removed or sent now until the decision is answered or withdrawn. The queue stays paused until the pick when Build both was chosen, so no other request changes the file under the comparison. A message sent to an idle thread still runs.
- **Notifications.** Both requesters are told when a decision opens and when it settles, except the person who acted. The **Decisions** switch in the notification settings controls these pushes and is on by default. The recap for someone who was away lists open, settled and withdrawn decisions.
- **Phone.** The conversation on the phone shows the card without buttons; decisions are answered on the web.
- **Alone.** A thread with one person shows no card, no raise action and no variants of a clash, and stores nothing extra.

### Choose between two pages

Yak can make two designs and let you pick. The conversation then shows a card with the question and a live picture of the two pages, A and B. This also works when you are alone in the thread, because the two pages are the answer to your own request.

1. Select **Compare side by side**. Both pages open over the whole window. Where two pages would be too small, such as in a small window or on a phone, the button reads **Compare A and B** and you see one page at a time. Switch with **A** and **B**, also on the keyboard. Escape closes the window.
2. To see only one page beside the conversation, select its picture, or **Open** in the list of files.
3. Select **Pick A** or **Pick B**, on the card or above the pages. **Mix** asks what to take from each, for example "B, but with the header of A".

Every page is laid out as on a desktop screen, 1280 pixels wide, and scaled down until its whole width shows. **100%** shows it at real size, and you scroll sideways to see the rest.

The pick goes to Yak as your next message, and the conversation keeps one line that says what was picked. Both pages stay as files of the thread. Once a second person has taken part, that line has a name, and people can mark which one they prefer before somebody picks.

## Working on output together

Only when two or more people have the same output open does anything below show. A thread with one person, a person in two tabs, a deployment without realtime (Reverb) and the phone app show and send none of it. Everything here appears on the output (a shared file, the running app's preview, code) and never in the composer or the conversation.

- **Pointers.** A teammate's pointer shows on a shared file with a name tag in their colour. It is placed on the element they are over, so it lands in the right place at another window width or scroll position, and it never leaves the output. It fades when the teammate stops moving and goes away when they leave the file. **Pointer visible** in the bar of the file hides your own pointer from others; it is on by default and shows only once someone else is on the same file. There are no pointers on the Before view. In note mode the pointer carries a small note marker. On the running app, a teammate's pointer shows the same way once notes on the running app are available (see below).
- **Note drafts.** While a teammate types a note on a shared file, on diff lines or in the source editor, the text appears next to the lines or element they are writing about ("Priya is writing: Make the amount bold"), with a caret that blinks briefly after each keystroke. It disappears when they save, cancel, select something else or leave. A draft is shown as plain text and is not saved anywhere until the note is saved.
- **Follow.** Click a teammate's face in the header when they have an output open. Yak opens what they have open and shows "Following Priya · same page" on that output, with a ring in their colour. On a shared file the scroll position follows too; on the running app only the page address follows. One click on **Stop** or on the same face ends it. Choosing another output, a file in a tree, closing the dock, the teammate leaving or going offline also ends it.
- **Join them.** When teammates have an output open that you do not, a chip above the composer says who is where ("Priya and Jonas are in board.html"). **Join them** opens that output.

How it travels: these are client events on the thread's presence channel (`client-where`, `client-cursor`, `client-note-draft`). They are not stored, they carry no email and the sender is always the channel member that sent them. Pointer updates are throttled to about 15 a second and drafts to 4 a second, and a slow connection sees fewer updates, never a backlog. A person's own pointer is sent only while someone else is at the same spot, and a note draft only while someone else is at the same output.

If an install turns on Reverb's rate limiting (`REVERB_APP_RATE_LIMITING_ENABLED`, off by default, 60 messages a minute), pointer events reach that limit quickly; leave it off, or raise the limit, for threads people work in together.

## Sandbox lifecycle and restore

The sandbox pauses when the thread is idle, stops after a while and is destroyed later. Yak may also remove a sandbox early to free disk or memory. Your branch, changes, conversation and shared files are kept. Send a message and Yak rebuilds the sandbox, with the newest version of each shared file back in it. Yak puts the newest files back first, up to half of the pull size limit (`YAK_THREADS_ARTIFACT_PULL_MAX_BYTES`, 256 MB by default, so 128 MB together). A file that does not fit stays out of the sandbox; you can still open it on the thread.

| Stage | When | Config |
| --- | --- | --- |
| Paused | After a turn ends and the sandbox is idle | |
| Stopped | The sandbox has been paused for 30 minutes | `YAK_THREADS_PAUSE_TO_STOP_MINUTES` |
| Destroyed | The sandbox has been stopped for 72 hours | `YAK_THREADS_STOP_TO_DESTROY_HOURS` |

A paused sandbox wakes in about a second. A stopped or destroyed one is rebuilt. The status shows **Rebuilding** with the step it is on, and your message is saved until Claude can read it. The steps are:

1. Clone the repo template
2. Check out the thread branch
3. Run .yak/setup.sh
4. Run the refresh triggers
5. Set up the extra repositories (only for multi-repo threads)
6. Restore the conversation
7. Start Claude

If a step fails, the status becomes **Rebuild failed**, the card shows the failed step with its error and the last lines of output, and sending is paused. Fix the cause if it is in your repository's setup, then select **Retry from this step**. Earlier steps are not repeated.

![The rebuild card with the failed step and Retry from this step](screenshot-thread-rebuild.png)

### The server of a sandbox does not answer

With [sandbox servers](operations.md#sandbox-servers), a sandbox can be on a server that stops answering. The thread then says **The server of this sandbox does not answer** and waits. It continues by itself when the server is back. **Rebuild on another server** starts it elsewhere from the last saved work, and loses what exists only in the old sandbox. For a private thread with unpublished work, only the owner can do that. See [A server that does not answer](operations.md#a-server-that-does-not-answer).

## Capacity limits

Yak runs a limited number of awake sandboxes. A thread that cannot get a slot waits (**Waiting for a sandbox**) and starts when one frees up. Yak stops a paused sandbox after the idle minutes set in `YAK_THREADS_EVICTION_GRACE_MINUTES` (10 by default) to make room. A waiting thread shows its place in line, and **Run next** moves it to the front and keeps the next free place for it.

| Limit | Default | Config |
| --- | --- | --- |
| Awake sandboxes, all people | 8 | `YAK_THREADS_AWAKE_CAP` |
| Awake sandboxes, one person (their threads and sub-threads) | 4 | `YAK_THREADS_PERSON_AWAKE_CAP` |
| Awake sandboxes, automation work (kept below the cap for all people) | 3 | `YAK_THREADS_AWAKE_CAP_AUTOMATION` |
| Awake sub-threads of one parent | 0 (as many as fit) | `YAK_THREADS_CHILD_AWAKE_LIMIT` |
| Turns running at once on one Claude account | 16 | Set per account, from 1 to 64 (see [Claude accounts](claude-accounts.md#turn-limit-per-account)) |

With [sandbox servers](operations.md#sandbox-servers), each server has its own limit of awake sandboxes, and the limits for one person and for automation work count over all servers together, without the idle sandboxes on a server that does not answer.

You see them in the **Environment** panel (**Awake sandboxes**, **Your share** and **Turns on** the account) and on the waiting card in the conversation. The waiting card shows which sandboxes are running and which are paused, with their idle minutes. Admins can change the account limit per account (see [Claude accounts](claude-accounts.md)).

## When a thread closes

A closed thread is read-only and its sandbox is removed. A person who can drive it can reopen it from the thread page (not one that moved to another thread, and not a sub-thread whose main thread is closed). A new message from a channel starts a new thread. In place of the message box, a card says why and when the thread closed and offers **Open again** and **Follow-up thread**. The follow-up form starts with a "Follows" line, and Yak tells the agent which thread to read, by its id and never by its title. A follow-up of a private thread starts private. Only a closed thread that you can see can be followed up. When you close a thread by hand, the dialog says how many pull requests stay open.

A thread closes by itself only after a merge: at least one pull request of its family was merged, and none is still open. Pull requests that were all closed without a merge leave the thread open, and so does time. An unused thread loses its sandbox after a while, and your next message rebuilds it. Two other kinds close by themselves: the thread of an automation run that had nothing to report, and the thread of a CI failure, a flaky test or a Sentry issue that Yak started itself when it finds nothing to do, for example because the failure is already fixed or an open pull request covers it. That one is in the **Closed** view and says "Yak found nothing to do". It stays open when Yak could not fix the problem, says that a person has to act, asks something or changed a file, and when somebody claimed it.

After a merge, a thread stays open when the person who merged chose so, or when they did not choose and Claude says that more is to do (see [Keep the thread open after a merge](#keep-the-thread-open-after-a-merge)). It also stays open while any thread of its family has an open pull request, pushed work without a pull request, a push error, an open question, a turn that runs or waits, a request waiting in the queue, a sub-thread or a part of a plan that has not started, or work that waits for CI or for a person. Closing a thread by hand is the exception: it always closes, and keeps the branches of open pull requests. A sub-thread's pull request goes out before its sandbox is removed.

## Use a thread on a phone

On a narrow screen the thread page shows tabs instead of panels: **Chat**, **Preview**, **Terminal** and **Details**. A dot on **Chat** shows that Claude is working. **Details** holds the Environment, Stack, Changes, PRs and Details panels. On the **Terminal** tab a **Shell** and **Files** switch picks which one you see. When the thread has a pull request, a row under the title says how it is doing. Tap it to see its CI and its reviews, and to merge it (see [Merge a pull request](#merge-a-pull-request)). Install Yak to your home screen to get push alerts (see [Notifications](notifications.md)).
