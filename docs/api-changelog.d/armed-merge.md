#### Merge when checks pass (2026-12-17)

Additions under spec 10.3, so the protocol stays 1.

New field on `GET threads/{thread}/pull-requests`: per pull request `armedMerge`, `null` or the merge that Yak makes as a person once the checks pass: `id`, `rowId`, `repo`, `number`, `url`, `state` (`armed`, `paused`, `held`, `merged`, `cancelled`, `failed`; open), `reason` (open), `detail`, `method`, `methodLabel`, `headSha`, `waitsForPush`, `source`, `armedBy` (`id`, `name`), `armedAt`, `resolvedAt` and `resolvedBy`. Only an armed, paused or held merge shows here.

New event type: `armed_merge`, which carries the same record whole on every change of state. Clients replace it by `id`.

Arming, cancelling and "Ask Yak to address it" are web routes only for now; the app shows the state and opens the thread for the choices.
