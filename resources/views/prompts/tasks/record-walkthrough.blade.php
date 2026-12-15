Record a walkthrough video and screenshots of the change already on this branch. This is the recording turn: the rules below replace the VISUAL CAPTURE rule of your standing instructions. Do not change code in this turn. If the capture shows that the feature is broken, stop and say what is broken.

Use `git diff` against the default branch to decide what the change touches: pages, commands, API responses or logic.

@include('prompts.partials.visual-capture')

Stop once `.yak-artifacts/` holds the script, manifest, shots and screenshots. Yak renders the cut and attaches it to the thread and the pull request. If the change has nothing a reviewer needs to confirm (a refactor, a dependency bump, tests or docs only), record nothing, say so in one sentence and end with the `skipped` status line.
