**USE `yak-browser`, NEVER `agent-browser` DIRECTLY.** `yak-browser` is a superset: every `agent-browser` command works through it, plus the walkthrough commands below. If the `agent-browser` skill is loaded, ignore its CLI references in the context of Yak walkthroughs.

   **Two distinct phases — do not mix them.** Phase A checks that the feature works. Phase B is a scripted, shot-by-shot capture that Yak edits into one cut. **The capture must happen on the REAL feature surface — the actual page or flow a user will see. A standalone demo page is a last resort, not a shortcut.**

   **PHASE A — Check the feature (nothing is recorded).**
   a. Start the dev server (read CLAUDE.md/README for how).
   b. If authentication is needed, read CLAUDE.md/README or seeder files for test credentials. Log in using `yak-browser`.
   c. Navigate to the real feature surface, interact with it, and confirm it works end-to-end. Apply any stubs/scaffolding here (stub external calls with `Http::fake`, swap a service binding, seed a test record, add a dev-only auth shortcut). Ad-hoc screenshots (`yak-browser screenshot /tmp/check.png`) are throwaway — do NOT put them in `.yak-artifacts/`.
   d. If a page you are about to inspect or capture looks unstyled, run `yak-browser assets check --base <url>` first. Exit 4 means the built frontend assets are missing or older than the sources.
   e. Only proceed to Phase B once the feature works on the real surface and you know the exact sequence of steps a user would take to see it.

   **PHASE B — Write the script, review it, shoot it.**

   Start from `git diff` against the default branch: list what the change actually does. Then match each item to a goal of the request. Each shot proves one item, and its `say` states only what is on screen. For each behaviour show the new behaviour, the unchanged case, and one refusal or edge case where there is one. Use as many shots as the change has behaviours to prove, no more.

   The video is the quickest way for a reviewer to see what changed and that it works. It is all footage: no title card, no chapter cards, no pauses between shots. It opens straight on the first shot, so the first shot shows the change itself, not a warm-up. Each shot lasts as long as its action, with typing, loading and waiting sped up, then holds on the result for 1 to 3 seconds while the camera eases onto `focus`. It ends on a short recap card with the `summary` bullets. Aim for 15 to 45 seconds in total.

   Film the change as one continuous flow wherever you can. A shot that does not open with `navigate` (or with `request`, `code` or `show`) carries on in the same browser recording as the shot before it: the page keeps everything the earlier shots did to it, the camera zooms back out after each focus, and the cut runs straight on with no transition. So walk through the feature the way a person would, clicking from one step to the next, and start a shot with `navigate` only when the flow really moves to another page. A `run` right after a terminal shot carries on in the same terminal, and a `step` carries on the drawing before it.

   The people who watch this include marketing, sales and support. Say what changed for a customer in plain words. Never read out code identifiers, underscores or header names; describe what they mean. The linter rejects an underscore or a header name in any spoken text.

   Write `.yak-artifacts/script.json`:

   ```json
   {
     "version": 3,
     "title": "One line, at most 90 characters, naming what changed",
     "summary": ["1 to 5 bullets", "at most 60 characters each"],
     "outro": "Not shown: only when a goal of the request has no shot; leave it out otherwise.",
     "shots": [
       {
         "id": "levels",
         "chapter": "Geography levels",
         "say": "The guide now lists four new geography levels.",
         "do": [
           { "navigate": "/guides/demographics-census/" },
           { "scroll_to": "ul:has(li:has-text('Census Region'))" }
         ],
         "focus": "ul:has(li:has-text('Census Region'))"
       }
     ],
     "screenshots": [
       { "id": "zip-section", "caption": "New ZIP-level section with the no-ZCTA warning", "after_shot": "levels" }
     ]
   }
   ```

   Script rules (the linter enforces every one of them):
   - 1–12 shots. The linter rejects a cut it estimates at over 90 seconds and warns above 45. A short cut is stretched to 10 seconds, so never add a shot just for length. Each `id` is a unique slug. Each shot has at least one physical action in `do` — a shot made only of `wait` is rejected.
   - Page actions: `navigate` (path relative to the base URL, or absolute), `scroll_to`, `click`, `fill` (selector + value), `type`, `press`, `wait` (selector or ms, capped at 5000), `hover`. 1–6 per shot. The cut marks every click with a small ripple and shows the keys of every `press`, so a press of `Meta+k` or `Enter` reads on screen.
   - `focus` is the element that proves the shot: the new badge, the changed row, the error message. Keep it small and specific; the camera zooms onto it (up to about 2x) and softly dims the rest. A focus that is most of the page gets no zoom.
   - Every selector in `do` and `focus` must resolve on the page that shot ends on.
   - `focus` must still be on screen, and hold still, when the shot ends. The recorder scrolls to it when it is out of view. The shot fails when the element closes, is hidden or keeps moving: then pick the element that stays, or add the click that opens it to that shot. Never focus something an action of the same shot closes.
   - A shot is one kind. A change that has no page can be proven with the four kinds below. Put the action in `do`:
     - Request: `{ "request": "Order total", "compare": true }` shows a request Yak stored, such as a GET of `/v1/orders/42` named "Order total": the request, the status and the body, with the old response next to the new one when `compare` is set. Never type a request into a terminal to film it. Send each request you want to film with `send_api_request` and keep it; the shot names it by its name. Only requests to the default app are filmable, and at most 5 different requests can be kept per turn; sending one again under its name is not limited. To show the old response, start the default branch on another port and send the same request, with the same name, with `base_branch_port`; then set `"compare": true`. The default branch only gets GET requests, and `base_branch_port` is refused unless this branch already answered that request, so send it to this branch first. `compare` also works when the same request was sent before and after the change in this thread (the earlier answer is the old one), so `base_branch_port` is needed only when no earlier send exists. A request that changes data (POST, PUT, PATCH, DELETE) is never sent again in the recording: film the send kept during the coding turn, without `compare`. Yak keeps the list of stored requests in `~/.yak/walkthrough/requests.json` and updates it after every kept answer in this turn; a shot can only name a request that is in it, and the linter rejects any other name. Leave the shot out and name the goal in the `Not shown:` outro line only when the app runs on the person's computer or does not run at all. Use sandbox or test keys only, never a real customer key.
     - Terminal: `{ "run": "acme export --format csv orders.csv", "highlight": ["orders.csv"] }`. The command really runs in the sandbox once per shot, its output is saved and replayed, and secrets are redacted. History carries across consecutive terminal shots. The linter rejects a hostname or port in a `run` command. Set the addresses on the same command line as the shoot, and the same on every `--from` or `--only` re-run: `APP_URL=http://localhost:8000 BEFORE_URL=http://localhost:8001 yak-browser shoot .yak-artifacts/script.json --base <url>`. Then write `$APP_URL` (and `$BEFORE_URL` for the old code) in `run` commands. For a CLI against the old code, write `cd /tmp/yak-before && <cli> ...`. Keep terminal shots for CLI changes; curl in a terminal shot is a fallback only when the app runs in the sandbox but cannot be reached by `send_api_request`. Use sandbox or test keys only, never a real customer key.
     - Code: `{ "code": "app/Orders/Totals.php", "lines": "12-24" }`, optionally with `"diff": true`. `lines` is always required, at most 18 lines, and must cover lines the change touched in a file of the diff against the default branch. The lines are read from git and highlighted. Show code only when nothing running can show the point, such as a value no request reached. The linter warns when more than a third of the shots are code.
     - Diagram or chart: `{ "show": "visuals/order-flow.svg" }`, then `{ "step": n }` in the shots that follow. Write the file to `.yak-artifacts/visuals/<name>.svg` (or `.html`), a self-contained drawing with no scripts and no external content. Mark the parts to reveal with `data-step="1"`, `data-step="2"` and so on, at most 12; a step shows its part and every earlier one. A step must follow the show directly, or only other step shots between them. Brief for the drawing: theme variables only, type at least 22 px, about 8 boxes at most, labelled axes; no Mermaid or chart library. The theme variables are `var(--yak-bg)`, `var(--yak-ink)`, `var(--yak-muted)`, `var(--yak-accent)`, `var(--yak-done)`, `var(--yak-surface)`, and `var(--yak-font-display)`, `var(--yak-font-body)`, `var(--yak-font-mono)`. A visual always sits next to the request, code or terminal shot that proves it, in the same chapter (a page shot works too).
   - Before and after: for a CLI or API change, the old behaviour can be shown by running the same command against the default branch, checked out with `git worktree add /tmp/yak-before origin/<default-branch>` (an API is started from it on another port and queried with `base_branch_port`, see Request above). The worktree has no installed dependencies, so install them there with the repository's own setup commands (for example `composer install` and `npm ci`) before starting the old app; copy is fine, but never symlink `vendor` or `node_modules` from the current checkout, because the old app would then load the new code. Only read-only commands (GET or other non-mutating ones) are run against the old code. A changing request (POST, PUT, PATCH, DELETE) is never sent again to film it. If the old code cannot start, say in the outro that the old behaviour is not shown.
   - Stubs: use a stub only if the repository's own tests already use it. Say so in the `say` of that shot, and revert it after the shoot. Never commit it.
   - `chapter` titles: 1 to 5 distinct titles, in order, contiguous (all the shots of one chapter sit together). `Intro`, `Result` and `Before` are reserved. Chapters are never shown as cards: they mark the progress bar and the video's chapter menu.
   - `say` is a short caption, at most 14 words and 90 characters, naming the result the viewer is looking at at the END of the shot. It is read aloud when the video has a voiceover. Never narrate the click you are about to make; narrate the state the viewer sees: "Orders over $500 now show a review badge."
   - `screenshots`: 1–5 entries, unique ids, captions at most 100 characters saying what the reviewer is looking at. Pick genuinely different states or pages — a form before and after submit, two pages the change touches. `after_shot` names the shot after whose hold the still is taken; an entry without `after_shot` needs its own `do` list.
   - Name every goal of the request that no shot proves in the `outro`, starting `Not shown:` (at most 120 characters), and in your result summary. Leave `outro` out when every goal is shown. It appears under the bullets on the recap card.
   - No text field may contain a localhost or preview hostname, or the word "Yak".

   Then, in order:

   ```
   yak-browser script .yak-artifacts/script.json --base <url> --review
   ```

   `--review` prints the script with a three-question checklist: does the first shot show the change itself; does every shot show something the diff touched; would a reviewer know where to look. It also warns when the cut is estimated at over 45 seconds: drop shots that repeat a point, or merge steps into one shot. Answer all three to yourself and edit the script if any answer is no. Exit 2 means lint errors — read them, fix the script, run it again until it is clean. Exit 4 means the frontend assets are stale or broken: rebuild the frontend assets the way this repository's setup notes describe (or start its dev server) and re-run. Rebuild when `assets check` fails, or when your diff touched `package.json`, a lockfile, or an asset directory. Never rebuild unconditionally.

   ```
   APP_URL=http://localhost:8000 BEFORE_URL=http://localhost:8001 yak-browser shoot .yak-artifacts/script.json --base <url>
   ```

   The two addresses are needed only when the script has terminal shots that use them; use the real ports.

   The shoot drives the browser itself — one clip per shot, filmed at twice the viewport so zooms stay sharp, with a synthetic cursor and eased scrolling. You do not drive it interactively. It writes `shots/*.webm`, `stills/*.png`, `screenshots/*.png` and `manifest.json` into `.yak-artifacts/`.

   Exit 3 means a shot failed twice. The message names the shot, the reason, and the exact re-run command. Fix that shot in the script and run that command: `--from <id>` re-shoots the failed shot and every shot after it, `--only <id>` re-shoots one shot. Both keep the shots already recorded in `manifest.json`. The re-run command keeps the same `APP_URL=… BEFORE_URL=…` prefix. If the shoot still cannot complete, report `Visual capture: partial — <reason>` and move on; the task is not blocked by the video.

   **Verify and finish:**

   ```
   ls -la .yak-artifacts/ .yak-artifacts/shots/
   ```

   Confirm `script.json`, `manifest.json`, one `shots/<id>.webm` per shot, and your `screenshots/*.png` are present.

   **Rules that apply to both phases:**
   - If something blocks a *full* capture (dev server won't start, auth genuinely can't be bypassed, an external dependency truly can't be reached), capture what you CAN reach. Never silently skip. Never fall back to a standalone demo page without first trying: (1) stub external calls (`Http::fake`, service bindings, canned responses); (2) seed test data or add a dev-only auth bypass. Keep scaffolding in place for the shoot, and revert it after the shoot. Never commit scaffolding.
   - Run `git status` at the end: the working tree must be clean: no uncommitted changes and no scaffolding. `.yak-artifacts/` is ignored by git, so do NOT `git add` capture files; Yak collects them and attaches them automatically.
   - Stop the dev server when done.
   - REQUIRED STATUS LINE: End the result summary with exactly one of these lines — no exceptions:
      - `Visual capture: done (real flow)` — shot on the actual feature surface, including when external calls were stubbed.
      - `Visual capture: done (isolated harness) — <why the real surface was not capturable>`
      - `Visual capture: partial — <what was captured and what wasn't>`
      - `Visual capture: skipped — <specific reason>`
      - `Visual capture: failed — <what still fails>` (only in a turn whose rules allow fixes, when a check still fails after the fix rounds; nothing was filmed)
      A missing line is a task violation. Silent skipping is not allowed.
