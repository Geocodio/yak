#### The composer's running turn says when it started and whether it runs (2026-12-15)

New fields only, so the protocol stays 1.

`composer.turn`, and the `turn` in the answer to raising the step limit, gain `startedAt`, the ISO time the agent started the turn (the time it was queued when the agent has not started), and `isRunning`, true while the turn runs and false while it waits for an account or a sandbox. The web composer shows a "Yak is working" bar with the turn's clock only while `isRunning` is true.
