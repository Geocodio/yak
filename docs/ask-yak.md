# Ask Yak

Ask Yak is one private conversation between you and Yak. Ask a quick question from any page, keep working, and look at the answer when it suits you. Work that changes code goes to a [thread](threads.md), which you can start from the conversation.

Everybody who is signed in has Ask Yak. See [Setup](#setup) for what it needs.

## Ask a question

1. Press `Cmd+K` (`Ctrl+K` elsewhere) and type the question.
2. Press `Enter`. The palette closes and you stay on your page. `Cmd+Enter` asks and opens the conversation too.

The yak at the top left shows how it goes. While Yak works, it rocks and three dots jump between its horns. It shows a number when an answer is new, and a red sign when a question needs a look. On a phone it sits in the middle of the bar at the bottom, and at the top right of a thread.

Words that look like a search, such as the name of a thread, still open the first match. Text that starts like work ("fix the login redirect") offers **Start a thread** first. `Enter` then starts the thread at once with your text, in the repository the row names.

## The conversation

Select the yak or press `Cmd+J`. The page drops down and shows the conversation behind it. `Esc`, `Cmd+J` or a click on the page brings the page back.

- Your questions are in bubbles on the right. The answers of Yak are on the left, beside its head.
- Yak knows which page you have open. The cross beside **Sees ...** leaves the page out of a question.
- You can ask several questions at once. Yak answers them in order.
- Yak can look up threads you can open, read from your connections, and read or run code in a private copy of a repository. It cannot change anything outside that copy.
- You can send files with a question. See [Files](#files).
- An answer can hold pictures. See [Pictures](#pictures).
- A question asked while you are offline goes out when you are back.
- Yak deletes each question after 7 days.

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

Ask for it in your own words, such as "make a thread for that", or say what you want changed. Yak writes the title and the description, picks the repository and opens the form under its answer. Nothing starts until you select **Start**. To change the text, edit it in the form or tell Yak what to change.

**Make this a thread** under any other answer opens the same form with the lines of that answer.

1. Change the title if you want.
2. Pick **Team** or **Only me**. The form starts with your default.
3. Leave out the lines, files and pictures that you do not want to share, and add your own words, such as what you want instead.
4. Check the repository, and pick **Change** or **Research**.
5. Select **Start**, or press `Cmd+Enter`.

If the conversation read a connection with sensitive data, the thread is always private. You can share it later with people who may use that connection.

The readers of the thread see the title, the ticked lines, files and pictures and the text in the form, and nothing else of the conversation. `Esc` closes the form and keeps what you typed until you reload the page.

## Who can see it

Only you. Teammates and admins cannot open the conversation, its files or its pictures, find it with search, or read it through a thread. On a shared Claude account the usage page shows the total of all questions together, and lists only your own.

## The Claude account

Pick the account under **Settings > Claude accounts > Your conversation**. The default is the shared Yak account. The next question runs on the account you pick, and the conversation stays. When the account is at its limit or its token expired, the question stays with the reason. Yak never moves it to another account by itself.

## Setup

Ask Yak needs a shared Claude account, or an account of your own that you picked for it. Without one, a question stays in the conversation and says so.

| Setting | Default | What it does |
| --- | --- | --- |
| `YAK_ASK_MODEL` | `sonnet` | The model family that answers |

Limits on sandboxes, memory and conversations at the same time are in [Operations](operations.md). `php artisan yak:ask-measure {email} {file}` measures how fast Yak answers a list of questions, one per line of the file. Add `--model=haiku` to compare a model. Add `--review=owner/repo#12` to ask the questions about a pull request.

## Questions in a review

A question about a place in a pull request runs like a question of this conversation: the same account, queue and limits. It differs in these ways:

- It stays out of the conversation, and Yak keeps it after the merge. Only you can read it.
- Claude gets the description, the Linear issues you can see in Linear with their comments, the checks and Yak's review, and reads the code at the newest commit of the pull request. It gets no threads and no connections.
- **Add to review** puts a comment into your pending review on GitHub. Nothing else goes to GitHub.
