#### What happens in a thread, in its list row (2026-12-27)

No new fields, so the protocol stays 1. Three fields of a `GET threads` row are filled in more cases, so that a client can say in one line what happens in a thread.

- **`needsYouDetail`** also has the words of the question a thread asks, and what blocks a thread: "Usage limit reached", "A credential was exposed", "Rebuilding the sandbox stopped" or "The repository is public now". A main thread with exactly one sub-thread that needs the person has the detail of that sub-thread. Before, only a failed task filled it. It stays plain text of at most 200 characters. Read `needsYouLabel` to tell an error ("Failed") from a question.
- **`step`** of a running thread is the title of the active step in its list of steps, when the thread has no step of its own.
- **`stateLine`** has three new lines for a thread in `your_turn` that has no open pull request: "Stopped", "Paused after a long run" and "Not on GitHub yet".
