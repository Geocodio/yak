## The Mac app (2026-12-14)

- `POST /api/app/v1/device/code` takes an optional `kind`, `phone` or `mac`. Without it the sign-in is a phone, as before. Any other value (including `computer`) answers 422.
- A Mac signs in through the same device flow and uses the app API with its device token. Its `device.kind` is `mac`.
- A Mac gets `403` with `{"error": "wrong_device_kind", "message": "This is not available on a Mac."}` on the phone-only routes: `web-session`, `push-tokens/{kind}`, `push-tokens/alert/test`, `live-activities` and `threads/{thread}/live-activity-channel`.
- A removed Mac answers `device_revoked` with "This Mac was removed in Yak. Sign in again in the Yak app."
- The protocol number stays 1.
- `GET /api/app/v1/me` answers `features.liveActivities: false` for a Mac, whatever the APNs setup. `web.embed` is unchanged and a Mac ignores it, because it cannot start a web session.
- A Mac signs in only through `device/code` and `device/token`: `device/pair` always makes a phone and ignores `kind`.
- The `invalid_token` message on app routes names "a phone or Mac" when the token belongs to a computer.
- `teleport.hasDevices` on a thread answer counts only the person's computers (CLI devices). A phone or a Mac no longer makes it true.
- `POST /api/app/v1/desktop-session` (Mac only) takes `{path}` and answers 201 `{redeemUrl, code, expiresAt}`. A phone gets `403` `wrong_device_kind`. The path must be a page of this Yak: one `/`, no `//` or `\` after it, no control character, at most 2,048 characters, and not `/login`, `/logout` or under `/desktop`; otherwise 422. It is throttled per device like `web-session`.
- The main window of the Mac app posts the `code` as a form field to `redeemUrl` (`POST /desktop/session`, from a web view whose user agent carries `YakDesktop/`). Yak answers 303 to the path with a normal web session. The code is valid for 60 seconds and works once. Every refusal is the same plain 403, and 10 failed tries a minute from one address answer 429.
- The web session belongs to the Mac: it ends at the next request when the Mac is removed. The main window then sees the redirect to `/login` and asks for a new code.
- A web session that came from a Mac token cannot add access that outlives the Mac. `POST /device/approve`, `POST /settings/devices/pairing-codes`, `POST /settings/ssh-keys` and `POST /settings/notifications/devices` answer `403` with "Use your browser for this. The Yak app cannot add devices, keys or accounts." The approval, Devices and SSH keys pages carry `isDesktopSession` and show that sentence in place of the add controls.
- Removing a Mac ends its web session at the next request and removes a remember cookie in that web view. A preview the person opened before the removal stays open for up to its own 8 hours, as with any browser session.
