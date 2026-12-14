## The Mac app (2026-12-14)

- `POST /api/app/v1/device/code` takes an optional `kind`, `phone` or `mac`. Without it the sign-in is a phone, as before. Any other value (including `computer`) answers 422.
- A Mac signs in through the same device flow and uses the app API with its device token. Its `device.kind` is `mac`.
- A Mac gets `403` with `{"error": "wrong_device_kind", "message": "This is not available on a Mac."}` on the phone-only routes: `web-session`, `push-tokens/{kind}`, `push-tokens/alert/test`, `live-activities` and `threads/{thread}/live-activity-channel`.
- A removed Mac answers `device_revoked` with "This Mac was removed in Yak. Sign in again in the Yak app."
- The protocol number stays 1.
