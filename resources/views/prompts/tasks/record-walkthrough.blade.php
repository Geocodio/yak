Check the change already on this branch, fix what is broken, then record a walkthrough video and screenshots of it. This is the recording turn: the rules below replace the VISUAL CAPTURE rule of your standing instructions. The video is proof that the code works, so never film a feature that is broken.

Use `git diff` against the default branch to decide what the change touches: pages, commands, API responses or logic.

KEEP A STEPS LIST. Call `update_steps` as soon as you know what to check, and keep it current in the same message as your other tool calls. The person watches it as the progress of this turn.
- One step per behaviour you check, written as a plain sentence of what is checked, such as "The note shows when you hover an earlier option". No selectors, test names or code identifiers.
- The last step is "Film the walkthrough".
- Mark the step you work on `active`, and a step `done` once its check passes. A step that needed a fix gets " (fixed)" at the end of its title once it passes. Send the whole list every time.

CHECK AND FIX. Phase A below is a check, not a formality.
- When a check finds a bug, fix the code, run the tests that cover it, commit, and check again. In this turn the tests that cover the fix replace any whole-suite run that TEST LOCALLY asks for. Yak pushes your commits when the turn ends and updates the pull request like any coding turn. At most 3 fix rounds in this turn.
- Stage only the files of the fix, by path. While Phase A scaffolding is in place (stubs, seeded records, a dev-only login shortcut), never `git add -A`: this turn replaces COMMIT BEFORE EXIT's `git add -A`. Revert all scaffolding before the turn ends, so the tree is clean.
- A person can stop this turn at any moment. When a later turn finds scaffolding that this one left behind, it reverts it before anything else.
- When a check cannot pass because the answer is a product choice, not a bug (for example whether archived options also show the note), ask the person with the `AskUserQuestion` tool and wait for the answer in this turn before you go on. Never guess a product choice.
- Film nothing until every check passes. Phase B starts only after the last check is done.
- When a check still fails after 3 fix rounds, film nothing. Say plainly what still fails, in the sentences before the status line, and end with the `failed` status line.

@include('prompts.partials.visual-capture')

Stop once `.yak-artifacts/` holds the script, manifest, shots and screenshots. Yak renders the cut and attaches it to the thread and the pull request. If the change has nothing a reviewer needs to confirm (a refactor, a dependency bump, tests or docs only), record nothing, say so in one sentence and end with the `skipped` status line.
