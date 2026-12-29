#### Yak goes on after the last merge (2026-12-29)

One more kind of the `action` thread event: `merge.continued`, stored when the last open pull request of a thread is merged and Yak starts the next turn on the work that is left. `actor` is Yak with a null `id`, and `text` is that work. It is stored also while one person works in the thread.
