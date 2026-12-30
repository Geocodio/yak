# Video Walkthroughs

When a change can be seen in a browser, changes what an API or CLI returns, or changes logic a reviewer should confirm, Claude asks for a walkthrough (the `request_walkthrough` tool) and Yak records it in a separate turn once the pull request is open. The recording gives way to people: a message that arrives while it runs stops it and is answered first, and after two such interruptions Yak stops trying and the pull request says no video is available, until Claude asks for a new one. A sub-thread that is part of a joint test does not record. The recording turn first checks the feature the way a person would and fixes any bug it finds before it films (at most 3 fix rounds); the thread shows each check live with a timer. When the answer to a check is a product choice, the turn asks a question and waits. If a check still fails after the fix rounds, nothing is filmed and the thread reads as failed. The pull request does not wait for the video: review starts while it records and renders. A walkthrough is a short video of the change working, built from a script Claude writes and a set of shots the sandbox captures. Yak renders the video and attaches it to the pull request. The video plays in its own shape (wide, square or tall) with no black bars. The note "Will be added when you open the pull request" shows only while that is still possible. This page covers the installation-wide look of that video and the repository settings that affect it. For how the render pipeline works, see [Architecture](architecture.md#walkthrough-videos). If a specific video is missing or failed, see [Troubleshooting](troubleshooting.md#walkthrough-video-did-not-appear).

## What a walkthrough shows

A walkthrough is footage from start to end: it opens straight on the first shot and ends on a short recap card, with no title card, chapter cards or pauses in between. Each shot plays its action, with typing, loading and waiting sped up, then holds on the result for 1 to 3 seconds while the camera zooms onto the element that changed and softly dims the rest. The recorder scrolls to that element when it is out of view, and records the shot again when the element is gone or still moving at the end, so a highlight never points at something that is not there. Shots that carry on the same flow are filmed as one continuous recording: the camera eases back out after each focus and the video runs straight on. A shot that opens a new page, request, code view or drawing crossfades in. Clicks show a small ripple, key presses show their keys, and a thin progress bar along the bottom marks where each chapter starts. Most videos run 15 to 45 seconds; none runs under 10 or, before voiceover, over 90. Each shot is one of five kinds:

- **Page**: a browser shot of the real page.
- **Request**: a request Yak sent and stored while it worked the change, shown with its status and body. For an API change it can show the old response from the default branch next to the new one. Yak sends the requests itself and keeps them; the narrator never types one, so what you see is what the running code answered. Only requests that read data are sent to the default branch, and a request that changes data shows its stored response.
- **Terminal**: a command that really runs in the sandbox, for example `acme export --format csv orders.csv`. Its output is saved and replayed, and secrets are redacted. For a CLI change it can also run the same read-only command against the default branch to show the old behaviour. If the old code cannot start, the video says the old behaviour is not shown.
- **Code**: up to 18 lines of a changed file, read from git and highlighted, for a point nothing running can show, such as a value no request reached.
- **Diagram or chart**: a hand-drawn SVG, such as an order flow, revealed step by step and always next to the shot that proves it.

Each shot proves one thing the change does, and its narration says only what is on screen. The people who watch include marketing, sales and support, so the narration is plain language and never reads out code, underscores or header names. Each caption is at most 14 words. Any goal of the request that no shot proves is named on the recap card, under its bullets, starting `Not shown:`. A change with nothing to confirm (a refactor, a dependency bump, tests or docs only) records nothing.

## A video for a pull request made outside Yak

A reviewer can ask Yak to record a video of a pull request that has none. Yak starts the branch in a sandbox and films its cases. The video shows only in Yak, and the pull request on GitHub does not change.

## Theming

Open **Settings > Video walkthroughs** (sign-in required, like every settings page). One theme applies to the whole installation. Saving a change never touches videos that already rendered. It applies from the next render.

![The Video walkthroughs settings page with color, font and logo fields next to a live preview](screenshot-video-theme.png)

### Colors and fonts

The page has six color fields:

| Field | Paints |
|---|---|
| Background | The recap card background |
| Progress bar | The bar along the bottom of the video |
| Text | Body text |
| Muted text | Secondary text |
| Accent | The ring around the focused element and the caption rule |
| Done | The checkmarks on the recap card |

There are three font roles: **Display**, **Body** and **Mono**. Each picker offers only the Google Fonts families the renderer bundles, so you cannot save an unsupported family.

**Reset to defaults** puts the installation defaults back. Once you have saved the theme, changes to the host's default theme settings no longer show. Use **Reset to defaults** to make them apply again.

### Logo

Upload a PNG or SVG, up to 512 KB. It shows in the top-right of the recap card. Yak rejects an SVG that is not well-formed XML or that contains scripts, `foreignObject` elements, event-handler attributes, external `href` references or animations that target them. Use **Remove** to go back to no logo.

### Render sample video

**Render sample video** queues a render of the current theme. Only one sample can render at a time. A **Download sample** link appears when it finishes, and the page checks for it every 10 seconds while a render is pending. If nothing appears after a few minutes, see [Troubleshooting](troubleshooting.md#walkthrough-video-did-not-appear).

### Live preview

The preview next to the fields needs a build file that the Docker image produces. Without it the page still saves, and only the preview player stays blank.

### Voiceover

Voiceover is read-only on this page. It shows **On** when the host has `ELEVENLABS_API_KEY` set. Without it, every walkthrough has captions only.

## Per-repository settings

The browser bar in each video shows a URL. By default that is the sandbox address. To show your public address instead, set a public site URL for the repository, in either place:

- **Public site URL** on the repository's page (see [Repositories](repositories.md#the-repository-page)). If `.yak/config.yml` sets it, the field is locked to the file value.
- `walkthrough.public_site_url` in `.yak/config.yml` (see [Repository config](repo-config.md#configyml)). It is an origin, up to 255 characters.

With neither set, the bar shows just the path with no host.
