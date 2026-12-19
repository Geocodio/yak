---
title: Push and pull from a sandbox shell as yourself
kind: feature
icon: terminal
---
- Shells in the Terminal panel and from `yak ssh` now run as a user of your own, so teammates' shells cannot read your sign-ins.
- While your shell is open, git and `gh` act as your linked GitHub account, and your commits carry your name.
- Run `yak ssh -A <thread>` to push over SSH with your own key instead.
