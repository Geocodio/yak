# Ask Yak

Ask Yak is one private conversation between you and Yak. Ask a quick question from any page, keep working, and look at the answer when it suits you. Work that changes code goes to a [thread](threads.md), which you can start from the conversation.

Everybody who is signed in has Ask Yak. See [Setup](#setup) for what it needs.

## Ask a question

1. Press `Cmd+K` (`Ctrl+K` elsewhere) and type the question.
2. Press `Enter`. The palette closes and you stay on your page. `Cmd+Enter` asks and opens the conversation too.

The yak at the top left shows how it goes. While Yak works, it rocks and three dots jump between its horns. It shows a number when an answer is new, and a red sign when a question needs a look. On a phone it sits in the middle of the bar at the bottom, and at the top right of a thread.

What `Enter` does depends on your text:

- **A question** goes to Yak. So does text that matches nothing else.
- **Words that look like a search**, such as the name of a thread, open the first match.
- **Work**, three words or more that start like "fix the login redirect", offers **Start a thread** first. `Enter` then starts the thread at once with your text, in the repository the row names. When the row says **You pick the repository**, the conversation opens with a form first.

While you type, **You asked before** lists up to three earlier questions about the same thing. Select one to go to its answer.

## The conversation

Select the yak or press `Cmd+J`. The page drops down and shows the conversation behind it. `Esc`, `Cmd+J` or a click on the page brings the page back.

- Your questions are in bubbles on the right. The answers of Yak are on the left, beside its head.
- Yak knows which page you have open. The cross beside **Sees ...** leaves the page out of a question.
- You can ask several questions at once. Yak answers them in order.
- You can send files with a question. See [Files](#files).
- An answer can hold pictures. See [Pictures](#pictures).
- **Stop** ends a question that waits or runs. What Yak wrote until then stays, and **Ask again** sends the question once more.
- When a question gets no answer, it stays with the reason and **Try again**.
- A question asked while you are offline goes out when you are back.
- Yak deletes each question after 7 days, with its answer.

## What Yak can use

- **Threads** that you can open.
- **[Connections](connections.md)** that you may use, and only their tools that read.
- **Code** of the repositories you can open. Yak reads and runs it in a private copy of the newest default branch. The copy has no network, one command can run for 3 minutes, and nothing in it is saved or pushed.

Yak cannot change anything outside that copy. A thread can.

Only a few conversations and copies run at the same time, for all people together. When all are in use, your question says that it waits for a free place and goes on by itself.

## Files

Send screenshots, PDFs, logs and other files with a question: use the paperclip, paste them, or drop them on the question box. A question takes up to 8 files of 10 MB each. The text names each file with a label such as `[Image #1]`.

- Paste or drop a file in the `Cmd+K` palette, and the conversation opens with the file and your text in the question box.
- Yak can open images, PDFs and text files. It cannot open other files, such as a zip or a video, but a thread can.
- **Start a thread** and **Make this a thread** take the files along. Untick a file to leave it out.
- Files that were not sent yet are lost when you reload the page. Yak then asks you to attach them again.
- Only you can open the files. They go when Yak deletes their question.

## Pictures

Yak adds a picture when it says more than words. You can also ask for one ("draw it", "show me the page"). Select a picture to see it large or to save it.

- **Drawings and charts**: Yak draws how something works, or a chart of numbers, in the colors of your look.
- **Screenshots of a thread**: Yak shows one that a thread already took, if you can open that thread.
- **New screenshots**: Yak starts the app in its private copy of the repository and takes one. The copy has no network and little memory, so not every app starts there. Yak then answers without it.

Yak looks at a screenshot before it shows it. Pictures from other websites never load in an answer.

## Make it a thread

There are three ways to open the form for a new thread:

- **Ask for it** in your own words, such as "make a thread for that", or say what you want changed. Yak writes the title and the description, picks the repository and opens the form under its answer. To change the text, edit it in the form or tell Yak what to change.
- **Make this a thread** under any other answer opens the form with the lines of that answer.
- **Start a thread** shows in the question box when your text starts like work. It opens the form with your text, without a question to Yak.

Nothing starts until you select **Start**:

1. Change the title if you want.
2. Pick **Team** or **Only me**. The form starts with your default.
3. Leave out the lines, files and pictures that you do not want to share, and add your own words, such as what you want instead.
4. Check the repository, and pick **Change** or **Research**.
5. Select **Start**, or press `Cmd+Enter`.

If the conversation read a connection with [sensitive data](connections.md#sensitive-data), or a thread that used one, the new thread is always private. You can share it later with people who may use that connection.

The readers of the thread see the title, the ticked lines, files and pictures and the text in the form, and nothing else of the conversation. `Esc` closes the form and keeps what you typed until you reload the page. The conversation keeps a line with the thread and its state.

## Who can see it

Only you. Teammates and admins cannot open the conversation, its files or its pictures, find it with search, or read it through a thread. On a shared Claude account the usage page shows the total of all questions together, and lists only your own.

## The Claude account

Pick the account under **Settings > Claude accounts > Your conversation**. The default is the shared Yak account. The next question runs on the account you pick, and the conversation stays.

- **An account you picked** is the only one Yak uses. When it is at its limit or needs a new secret, your questions stay with the reason until you pick another account or it works again.
- **The shared account** can be covered by another shared account while it is at its limit, for example by the [fallback account](claude-accounts.md#fallback-account). New questions then run on that account until the reset. Without a cover, they stay with the reason. Another person's own account never answers your questions.

Threads that you start from the conversation run on the account of your threads.

## Setup

Ask Yak needs a shared Claude account, or an account of your own that you picked for it. Without one, a question stays in the conversation and says so.

| Setting | Default | What it does |
| --- | --- | --- |
| `YAK_ASK_MODEL` | `sonnet` | The model family that answers |

Limits on sandboxes, memory and conversations at the same time are in [Operations](operations.md#capacity-and-lifecycle-settings). `php artisan yak:ask-measure {email} {file}` measures how fast Yak answers a list of questions, one per line of the file. Add `--model=haiku` to compare a model. Add `--review=owner/repo#12` to ask the questions about a pull request.

## Questions in a review

On the [review page](dashboard.md#review-a-pull-request) you can ask about one place, or about all of it. Select a line, type your question and choose **Ask Yak**, or choose **Ask about this pull request**. The answers show at their place and under **Questions**.

Such a question runs like a question of this conversation: the same account, queue and limits. It differs in these ways:

- It stays out of the conversation, and Yak keeps it after the merge. Only you can read it.
- Claude gets the description, CI, Yak's findings and up to 5 linked Linear issues that you can see in Linear, with their comments. In a public repository it gets no Linear issues. It reads the code at the newest commit of the pull request, and gets no threads and no connections.
- **Add to review** turns an answer into a comment, which you can change first. A comment on a line of the changes goes into your pending review on GitHub. Any other comment stays in Yak until you send the review, and then goes into its text. The question and the answer never go to GitHub by themselves.
