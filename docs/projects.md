# Projects

Bigger work takes several threads. A project holds them together: its threads share files, instructions and decisions, and one page shows what waits for you, what runs and what is done.

Every project is for the whole team. Everyone sees it, and the threads in it are for the team too. A thread whose repository you cannot open on GitHub stays hidden from you: the project page only says how many there are.

## Start a project

- **New project.** Select **All projects** in the sidebar, then **New project**. A name is enough, and two projects cannot have the same name, also when one is closed. Searching for a name that does not exist offers a project with that name.
- **From a thread.** Open the **…** menu of the thread, or the project line above its title, and choose **Make this thread a project**. The thread goes on, and the files it shared come along. Yak names the files that stay behind, such as a PDF or a zip when Claude has seen a [shared key](keys.md) in the thread: Yak cannot check those for the key. The project gets the title of the thread as its name. When another project has that name, Yak asks for a different one.
- **From Linear.** See [Projects in Linear](#projects-in-linear).

## Find a project

**Your projects** stands at the top of the thread list. It shows the projects in which you have an open thread and the projects you pinned, each with the number of its threads that wait for you. **All projects** opens the full list: yours first, then those of the team, then those that are only in Linear. Search it by name or by the number of a Linear ticket.

Pin a project to keep it in the sidebar when you have no thread in it. A closed project leaves **Your projects**.

You can also group the thread list by **Project** (see [The thread list](threads.md#the-thread-list)). A closed project stays there with a **Closed** badge while it has open threads.

## The project page

The box on top starts the next thread of the project. It uses the repository of the newest thread you can open; pick another one below the box, or select **More options** for the full form.

Below it are the threads by what they need: first those that wait for you, with the question and its answers in place, then what is in progress, and then what is done. The files, the instructions and the decisions stand beside them.

### Files

Every thread of the project can read its files. Claude finds them in `/home/yak/project` in the sandbox, outside the checkout, so they are never committed.

- When Yak finds that a file it made helps the other threads, it adds the file to the project and says so in the thread. **Undo** takes the file out again.
- You can add a file on the project page, and take one out.
- When a file has a new version, each thread that read it says so. Claude reads the new version with the next message. **Read it now** does it at once, and **What changed** shows both versions.
- When two threads change the same file at the same time, the project keeps both. The second one gets a name of its own, and the thread says so.
- When a file does not open, the thread goes on without it and offers **Try again**.
- A file stays in the project when its thread leaves.
- A file that comes from a repository you cannot open is hidden from you. A thread reads such a file only when everyone who can see the thread can also open that repository.
- The same goes for a file with data of a [sensitive connection](connections.md): only people who may use that connection can open it, and threads read it only when everyone who can see them may use it.

A project holds up to 100 files.

### Instructions

One text that every thread of the project follows, up to 10,000 characters. Open threads follow a change from their next message. If somebody else changed the text while you wrote, Yak shows you theirs before you save yours.

### Decisions

A decision is something that every open thread must follow from its next message on. Only a person makes one. An answer to a question is not a decision by itself.

- In a thread of the project, select **Keep as a decision** under your own message or answer. You can change the text first. For an answer, the question comes along.
- On the project page, select **Add**.

Each decision shows its date and the thread it came from, or who wrote it. You can remove it, and undo that. A project holds up to 100 decisions of up to 2,000 characters each.

### Roadmap

**Ask for a roadmap** starts a thread that draws one page: where we stand, what needs you, the whole thing with what is there and what is missing, what changed and what is next. A part with nothing in it is left out. The page is a normal file of the project. Select the button again to bring it up to date.

## Move a thread

The project stands above the title of a thread. Open the menu beside it to move the thread to another project or to take it out. Your own projects come first, and the search looks through Yak and Linear. The Overview rail lists the files and decisions that the thread uses and what it gave to the project.

- **Undo** takes a move back.
- Moving a thread in Yak does not move its ticket in Linear.
- The thread goes on with the files, instructions and decisions of its new project.
- Sub-threads always belong to the project of their main thread.
- Only the owner can move a private thread into a project. It becomes visible to the team at once, and the owner gets a message with **Undo**. Undo makes the thread private again and takes what it gave to the project out for good.

When a thread leaves a project it stays visible to the team until its owner changes that. When its owner makes it private, it leaves the project.

## Projects in Linear

This part needs the Linear channel (see [Linear](channels.md#linear-optional)). Without it, everything else on this page works.

A project can belong to one project in Linear. Choose **Link to Linear** in the menu of the project, or **Use in Yak** beside a Linear project on **All projects**.

- A thread whose ticket is in the Linear project joins by itself. When Yak does not have that project yet, its first thread starts it. A thread from before that offers **Use it in Yak** instead.
- Open threads without a project join at once when you make the link, with one **Undo** for all of them: the team threads that you can open, and your own private ones. Yak says how many of yours were private, because the whole team sees them now. The owner of any other private thread is asked first. Threads in another project stay there.
- When somebody moves the ticket to another project in Linear, the thread follows. When the ticket goes to a project that is completed, canceled or of a private team, or to no project, the thread leaves its project. A thread with several tickets follows the one that was added last.
- A private thread follows at once only when its owner moved the ticket. Otherwise the thread asks its owner first. After a no, the thread stays private and the ticket stays where it is.
- A thread that you moved by hand stays where you put it until its ticket moves again.
- Projects of a private Linear team, and projects that are completed or canceled, never start a project in Yak by themselves.

When Linear does not answer, threads stay where they are. Yak says so and catches up later. It compares all tickets with Linear every ten minutes, so a missed event is corrected.

## Close a project

A project that belongs to Linear closes when it is completed or canceled there. You can close any project yourself in its menu. Its open threads stay open, stay in the sidebar and go on.

A closed project opens again when a new thread starts in it, when a thread moves into it, or when you select **Open again**. The page says who or what opened it, with **Undo**. A message in one of its threads does not open it. When Linear closed the project and it becomes active there again, it opens too. A project that a person closed stays closed.

## Public repositories

A thread in a public repository gets the files, instructions and decisions of its project like any other thread. Its instructions say that they are private and must not go into commits, branches or pull requests. A file that such a thread gives the project is marked for the other threads as one that outsiders can have shaped. See [Public repos](public-repos.md).

## Teleport

The files of the project stay on Yak when you move a thread to your computer. The teleport dialog lists what goes along and what stays. See [Teleport](teleport.md).
