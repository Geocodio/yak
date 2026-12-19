#### The merge conflicts of a thread's pull request and their fix (2026-12-18)

New fields and values only, so the protocol stays 1.

`composer.conflicts` is null, or `{rowId, number, base, state, since, canFix}` for the open pull request that conflicts with its base branch `base`. `state` is `none` while nobody works on the conflicts, `waiting` while Yak's fix waits for its turn, `fixing` while the turn runs and `pushing` while its commits go to GitHub, with `since` as the time the push began. `canFix` is true when this person may ask for the fix with `POST threads/{thread}/pull-requests/{rowId}/fix`, where `rowId` is the same id the pull request panel uses.

`milestones` gain the keys `conflicts_resolved`, `pushing`, `checks_running` and `conflicts`, and the tone `running` for work that goes on now.

Three more kinds of the `action` thread event: `conflicts.fix_requested` (a person asked), `conflicts.found` (Yak starts the fix by itself) and `conflicts.none_left` (the conflicts were gone before Yak got to them). `text` names the base branch on the last two, whose `actor` is Yak with a null `id`. These and `ci.fix_requested` are stored also while one person works in the thread.

A thread whose pull request has conflicts is in the state `your_turn` with the line "Conflicts", in place of "Checks running" or "Checks failed". While Yak works on the conflicts, its state is `working` with the line "Fixing merge conflicts".
