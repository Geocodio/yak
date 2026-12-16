`.yak/preview.yml` is a YAML mapping at the repository root. Unknown keys are rejected. The keys:

- `port` (integer 1 to 65535, REQUIRED): the port the app listens on.
- `health_probe_path` (string starting with `/`, REQUIRED): the path Yak requests to check the app is up. Not `health_path`.
- `cold_start` (string, optional, no default): the shell command that starts the dev server from a stopped sandbox. It runs through `bash -lc` from the home directory, so `cd /workspace` first. It must return; start long-running servers in the background (`nohup ... &`).
- `checkout_refresh` (string, optional, no default): the command that refreshes the app after a new commit (install, migrate, build).
- `cold_start_timeout_seconds` (integer >= 1, default {{ config('yak.deployments.default_cold_start_timeout_seconds') }}): how long Yak waits for `cold_start`, and in a thread preview for the health probe to answer after it. Raise it when the first start pulls images or builds.
- `wake_timeout_seconds`: deprecated and ignored. Do not add it.
- `checkout_refresh_timeout_seconds` (integer >= 1, default {{ config('yak.deployments.default_checkout_refresh_timeout_seconds') }})
- `health_probe_timeout_seconds` (integer >= 1, default {{ config('yak.deployments.default_health_probe_timeout_seconds') }})
- `apps` (list, optional): several apps served from one sandbox, each on its own preview host. Each entry has `name` (lowercase letters, digits and single dashes, max 20, unique, REQUIRED), `default` (boolean, at most one), `port` (integer; defaults to the top-level `port`) and `path` (starts with `/`, defaults to `/`). Without `apps` the preview is one app. Each entry can also have an `api` block.
- `api` (mapping, optional): the HTTP API an app serves, for the request client. Top level without `apps`; with `apps`, only inside an app. Keys: `openapi` (path inside the repository, or a path starting with `/` that the running app serves the spec at; no `..`), `base_path` (starts with `/`), `test_keys` (list of up to 5, each with `label` (max 40, unique, not `none`), `command` (prints the key) or `value` (the key itself, such as one the seeders make; give one of the two), `in` (`query`, `header`, `bearer` or `basic`; a `basic` key is `user:password`) and `name` (required for `query` and `header`: letters, digits, `_`, `-`, max 64)).

Example:

```yaml
port: 3000
cold_start: cd /workspace && nohup npm run dev > /tmp/dev-server.log 2>&1 &
health_probe_path: /
```
