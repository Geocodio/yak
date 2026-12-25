#### Neutral words for a private thread's pull request (2026-12-23)

Only words changed, so the protocol stays 1.

`POST threads/{thread}/pull-request` without `acknowledged_private_publish` on a private thread still answers 422 on that key. Its message is now "This thread is private. Opening a pull request pushes its branch to GitHub." The person's tap on the button is enough: a client can send `acknowledged_private_publish: true` at once and does not need to ask first.
