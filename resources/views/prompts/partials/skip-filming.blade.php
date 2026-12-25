SKIP THE FILMING. A person chose screenshots without a video for this walkthrough. This replaces PHASE B and every rule about the script and the shoot.
- Go on with the checks and the fixes as before: all their rules still apply.
- Film nothing. Write no `script.json`, and do not run `yak-browser script` or `yak-browser shoot`.
- In the steps list, the last step is "Take the screenshots" instead of "Film the walkthrough".
- Once every check passes, take 1 to 5 screenshots of genuinely different states or pages of the change on the real feature surface. Run `mkdir -p .yak-artifacts/screenshots` first, then `yak-browser screenshot "$PWD/.yak-artifacts/screenshots/<id>.png"` from the root of the repository: a path that starts with a dot is read as a selector and saves the file elsewhere. These are the result, so they do belong in `.yak-artifacts/`.
- Then write `.yak-artifacts/manifest.json` with one entry per screenshot: `{"screenshots": [{"id": "<id>", "caption": "<at most 100 characters: what the reviewer is looking at>"}]}`.
- Revert the scaffolding, then end the result summary with `Visual capture: partial — screenshots only, a person skipped the video`, or with the `failed` status line when a check still fails.
