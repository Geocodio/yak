<p align="center">
  <img src="docs/mascot.png" alt="Yak mascot" width="512">
</p>

<h1 align="center">Yak</h1>

> [!IMPORTANT]
> Yak is an internal tool that we build for our own team at Geocodio. You're more than welcome to install it and run it yourself, but the onboarding experience might be a bit rough. It's opinionated, because it's built around how we work, and we don't provide support for it.
>
> It's also in rapid development and changes a lot from day to day, so expect things to break or move without notice.

<p align="center">
  <strong>Yak is a coding agent for your team. It works through issues, fixes and features end to end and opens a pull request for review. It also checks pull requests line by line and serves a preview for every branch. One shared sandbox fleet powers all three.</strong>
</p>

<p align="center">
  <a href="LICENSE">MIT License</a> &middot;
  <a href="CONTRIBUTING.md">Contributing</a> &middot;
  <a href="https://geocodio.github.io/yak/docs/">Documentation</a>
</p>

---

## What It Does

- **Opens PRs for review.** Takes work from Slack, Linear, Sentry, GitHub, forwarded email and the dashboard; runs Claude in an isolated sandbox; opens a pull request and waits for CI
- **Works in threads.** Each piece of work is a thread you can steer while Claude works, split into sub-threads, or spread across several repositories with one pull request per repository
- **Moves between Yak and your computer.** Teleport a Claude Code session to Yak and back with the `yak` command, or open a shell in the sandbox with `yak ssh`
- **Checks pull requests.** Line-level comments, `suggestion` blocks, and a feedback dashboard
- **Serves previews.** A thread shows a live preview of its work, and every open PR gets its own URL behind sign-in that hibernates when idle
- **Shared sandbox fleet.** One Incus + ZFS substrate, one GitHub App, one Inertia dashboard, one cost model across all workflows
- **Uses your Claude accounts.** Each person adds their own Claude account, and each thread runs on one fixed account

## How It Works

<p align="center">
  <img src="docs/what-yak-does.png" alt="Yak picks up tasks from Slack, Linear, and Sentry and delivers pull requests" width="720">
</p>

## Quick Start

See the [Setup Guide](https://geocodio.github.io/yak/docs/setup/) for provisioning a fresh server with Ansible, or the [Development Guide](https://geocodio.github.io/yak/docs/development/) for running Yak locally.

## Channel Support

| Channel  | Input (receive tasks) | Notifications (send updates) |
|----------|-----------------------|------------------------------|
| Slack    | Yes                   | Yes                          |
| Linear   | Yes                   | Yes                          |
| Sentry   | Yes                   | --                           |
| GitHub   | Yes (PR review events)| Yes (PR checks, comments)    |
| Email    | Yes                   | Yes                          |
| Dashboard| Yes                   | Yes (push notifications)     |

## Design Philosophy

- **Laravel-native** -- built on Laravel 13, Inertia 3, and React on `@geocodio/console-ui`.
- **Channel-agnostic** -- driver-based architecture makes it easy to add new input and notification channels.
- **State machine driven** -- every task follows a defined lifecycle with explicit transitions.
- **AI-assisted, human-supervised** -- tasks are automated but observable through the dashboard and notifications.

## Documentation

Full documentation is hosted at **[geocodio.github.io/yak/docs](https://geocodio.github.io/yak/docs/)**.

- [Concepts](https://geocodio.github.io/yak/docs/concepts/)
- [Threads](https://geocodio.github.io/yak/docs/threads/)
- [Multi-repo threads](https://geocodio.github.io/yak/docs/multi-repo/)
- [Sub-threads](https://geocodio.github.io/yak/docs/sub-threads/)
- [Previews](https://geocodio.github.io/yak/docs/previews/)
- [Teleport](https://geocodio.github.io/yak/docs/teleport/)
- [SSH and terminal](https://geocodio.github.io/yak/docs/ssh/)
- [yak CLI](https://geocodio.github.io/yak/docs/cli/)
- [Claude accounts](https://geocodio.github.io/yak/docs/claude-accounts/)
- [Notifications](https://geocodio.github.io/yak/docs/notifications/)
- [Pull Request Checks](https://geocodio.github.io/yak/docs/pr-review/)
- [Channels](https://geocodio.github.io/yak/docs/channels/)
- [Repositories](https://geocodio.github.io/yak/docs/repositories/)
- [Repository config](https://geocodio.github.io/yak/docs/repo-config/)
- [Prompting](https://geocodio.github.io/yak/docs/prompting/)
- [Setup](https://geocodio.github.io/yak/docs/setup/)
- [Upgrading to threads](https://geocodio.github.io/yak/docs/upgrading/)
- [Operations](https://geocodio.github.io/yak/docs/operations/)
- [Architecture](https://geocodio.github.io/yak/docs/architecture/)
- [Troubleshooting](https://geocodio.github.io/yak/docs/troubleshooting/)
- [Development](https://geocodio.github.io/yak/docs/development/)

## Contributing

We welcome contributions! Please read our [Contributing Guide](CONTRIBUTING.md) to get started.

## License

Yak is open-sourced software licensed under the [MIT license](LICENSE).

Copyright 2026 Geocodio
