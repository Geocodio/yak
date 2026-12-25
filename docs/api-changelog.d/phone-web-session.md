## A full web session for a phone (2026-12-21)

- `POST /api/app/v1/desktop-session` now accepts a phone as well as a Mac, with the same body, answer, path rules and throttle. A phone no longer gets `403` `wrong_device_kind` there.
- `POST /desktop/session` accepts a web view whose user agent carries ` YakApp/` or ` YakDesktop/`, with a space before it. The answer is the same `303` to the path with a full web session.
- The session belongs to the phone and ends at the next request when the phone is removed. It has the limits of a Mac's session: it cannot add devices, SSH keys, GitHub accounts, push registrations or sender addresses, and `isDesktopSession` is `true` on its pages.
- A signed-out web view of either app that opens `/` is sent to `/login`, where the app asks for a new code.
- `POST /api/app/v1/web-session` and its restricted session are unchanged. The protocol number stays 1.
