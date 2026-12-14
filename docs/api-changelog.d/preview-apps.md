#### Apps of a preview (2026-12-14)

Additions, so the protocol stays 1.

The `preview` object of a thread, and each entry of `preview.targets`, now has `apps`: the apps the repository's `.yak/preview.yml` declares, default first. Each has `name`, `url` (null when the app has no address of its own), `path` and `isDefault`. A preview without declared apps lists one app named `default`. A client that ignores `apps` keeps working: `url` is still the default app.

The preview ticket request takes an optional `app` (an app name from `apps`) and mints the ticket on that app's address.

The fixtures that carry a `preview` object gained `apps`.
